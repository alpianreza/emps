import { Head, router, usePage } from '@inertiajs/react';
import { Grid3X3, List, PencilLine, Search, Trash2, Upload } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import CircularProgressOverlay from '../../components/CircularProgressOverlay';
import ConfirmDeleteModal, { type DeleteTarget } from '../../components/ConfirmDeleteModal';
import DateInputDdMmYyyy from '../../components/DateInputDdMmYyyy';
import EmployeePicker from '../../components/EmployeePicker';
import InfoTooltip from '../../components/InfoTooltip';
import Modal from '../../components/Modal';
import OpScoreBoard, {
    type OpScoreBoardData,
    type OrgDeptOption,
    statusBadgeClass,
} from '../../components/OpScoreBoard';
import { formatDateId, todayIsoLocal } from '../../lib/dateFormat';
import { useImportProgress } from '../../lib/useImportProgress';

function skillGradeLabel(level: number): string {
    switch (level) {
        case 4:
            return 'A';
        case 3:
            return 'B';
        case 2:
            return 'C';
        case 1:
            return 'D';
        default:
            return '—';
    }
}

function gradeFromAvgScore(avg: number): number {
    if (avg >= 87.5) return 4;
    if (avg >= 62.5) return 3;
    if (avg >= 37.5) return 2;
    return 1;
}

function skillGradeBadgeClass(level: number): string {
    switch (level) {
        case 4:
            return 'bg-emerald-50 text-emerald-700 border-emerald-200';
        case 3:
            return 'bg-[#EEF4FC] text-[#1E4D8C] border-[#C7DCF5]';
        case 2:
            return 'bg-amber-50 text-amber-800 border-amber-200';
        case 1:
            return 'bg-rose-50 text-rose-700 border-rose-200';
        default:
            return 'bg-slate-100 text-slate-500 border-slate-200';
    }
}

function skillTypeLabel(type: string): string {
    switch (type) {
        case 'operation':
            return 'Operasi';
        case 'machine':
            return 'Mesin';
        case 'quality':
            return 'Kualitas';
        case 'technical':
            return 'Teknis';
        case 'administrative':
            return 'Administrasi';
        default:
            return type;
    }
}

interface MatrixItem {
    id: number;
    employee_id: number;
    employee_code: string;
    employee_name: string;
    employee_department_id: number;
    employee_department_name: string;
    skill_category_id: number;
    category_code: string;
    category_name: string;
    skill_type: string;
    current_level: number;
    current_score: string;
    last_assessed_at: string;
}

interface PageProps {
    canManage: boolean;
    canVerify: boolean;
    smvEnabled: boolean;
    month: string;
    monthLabel: string;
    activeTab: 'scores' | 'matrix' | 'assessments' | 'efficiency' | 'standards';
    filters: { search: string; departmentId: number | null; sectionId: number | null };
    board: OpScoreBoardData;
    matrix: MatrixItem[];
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
    skillCategories: Array<{
        id: number;
        code: string;
        name: string;
        skill_type: string;
        department_id?: number | null;
        department_name?: string | null;
    }>;
    operations: Array<{
        id: number;
        operation_code: string;
        operation_name: string;
        standard_smv: string;
    }>;
    departments: OrgDeptOption[];
    kpiDepartments?: OrgDeptOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = todayIsoLocal();

const GRADE_PILLS: Array<{ level: number; label: string; activeCls: string }> = [
    { level: 4, label: 'A', activeCls: 'bg-emerald-600 text-white border-emerald-600' },
    { level: 3, label: 'B', activeCls: 'bg-[#1E4D8C] text-white border-[#1E4D8C]' },
    { level: 2, label: 'C', activeCls: 'bg-amber-500 text-white border-amber-500' },
    { level: 1, label: 'D', activeCls: 'bg-rose-600 text-white border-rose-600' },
];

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
    kpiDepartments = [],
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const kpiDeptOptions = kpiDepartments.length > 0 ? kpiDepartments : departments;
    const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);

    // Matrix tab view & filters (bounded height + pagination)
    const [matrixView, setMatrixView] = useState<'grid' | 'list'>('grid');
    const [matrixSearch, setMatrixSearch] = useState('');
    const [matrixLineFilter, setMatrixLineFilter] = useState('');
    const [matrixPageSize, setMatrixPageSize] = useState(20);
    const [matrixGridPage, setMatrixGridPage] = useState(1);
    const [matrixListPage, setMatrixListPage] = useState(1);
    const [asmPage, setAsmPage] = useState(1);
    const importProg = useImportProgress();

    // Modal 1: Multi-Skill Batch Assessment (Grade A–D, optional photo & notes)
    const [asmModal, setAsmModal] = useState(false);
    const [asmEmpId, setAsmEmpId] = useState<number | null>(null);
    const [asmEmpLabel, setAsmEmpLabel] = useState<string | null>(null);
    const [asmDeptFilter, setAsmDeptFilter] = useState('');
    const [asmDate, setAsmDate] = useState(TODAY);
    const [asmRatings, setAsmRatings] = useState<Record<number, number>>({});
    const [asmNotes, setAsmNotes] = useState('');
    const [asmLink, setAsmLink] = useState('');
    const [asmAutoVerify, setAsmAutoVerify] = useState(canVerify);
    const [asmEvidence, setAsmEvidence] = useState<File | null>(null);

    // Modal 1B: Import Skill Matrix Excel / CSV
    const [importModal, setImportModal] = useState(false);
    const [importFile, setImportFile] = useState<File | null>(null);
    const [importFileKey, setImportFileKey] = useState(0);
    const [importDeptId, setImportDeptId] = useState(() => {
        const sew = kpiDeptOptions.find((d) => d.name.toLowerCase() === 'sewing');
        return sew ? String(sew.id) : '';
    });
    const [importDate, setImportDate] = useState(TODAY);
    const [importing, setImporting] = useState(false);

    // Modal 2: Verify Assessment
    const [verifyTarget, setVerifyTarget] = useState<{
        id: number;
        employee_name: string;
        summary: string;
    } | null>(null);
    const [verDecision, setVerDecision] = useState('verified');
    const [verNotes, setVerNotes] = useState('');

    // Modal 3: Publish SMV Standard
    const [smvModal, setSmvModal] = useState(false);
    const [smvForm, setSmvForm] = useState({
        operation_id: operations[0] ? String(operations[0].id) : '',
        style_code: '',
        smv_minutes: '1.25',
        effective_date: TODAY,
        sync_to_operation: true,
        notes: '',
    });

    // Modal 4: Record SMV Efficiency
    const [effModal, setEffModal] = useState(false);
    const [effEmpId, setEffEmpId] = useState<number | null>(null);
    const [effEmpLabel, setEffEmpLabel] = useState<string | null>(null);
    const [effForm, setEffForm] = useState({
        period_date: TODAY,
        source_reference: 'IE_TIME_STUDY',
        earned_minutes: '430',
        available_minutes: '480',
        notes: '',
    });

    const effPreviewPct = useMemo(() => {
        const earned = Number.parseFloat(effForm.earned_minutes);
        const avail = Number.parseFloat(effForm.available_minutes);
        if (!Number.isFinite(earned) || !Number.isFinite(avail) || avail <= 0) return null;
        return ((earned / avail) * 100).toFixed(2);
    }, [effForm.earned_minutes, effForm.available_minutes]);

    // Modal 5: Add Skill Category
    const [skillCatModal, setSkillCatModal] = useState(false);
    const [catForm, setCatForm] = useState({
        name: '',
        skill_type: 'machine',
        department_id: '',
        description: '',
    });

    // Matrix derived data: available lines, filtered list, pivot rows & columns
    const matrixLineOptions = useMemo(() => {
        const map = new Map<string, string>();
        for (const m of matrix) {
            if (m.employee_department_name && m.employee_department_name !== '-') {
                map.set(String(m.employee_department_id), m.employee_department_name);
            }
        }
        return Array.from(map.entries())
            .map(([id, name]) => ({ id, name }))
            .sort((a, b) => a.name.localeCompare(b.name, 'id', { numeric: true }));
    }, [matrix]);

    const filteredMatrix = useMemo(() => {
        const q = matrixSearch.trim().toLowerCase();
        return matrix.filter((m) => {
            if (matrixLineFilter && String(m.employee_department_id) !== matrixLineFilter) {
                return false;
            }
            if (!q) return true;
            return (
                m.employee_name.toLowerCase().includes(q) ||
                m.employee_code.toLowerCase().includes(q) ||
                m.employee_department_name.toLowerCase().includes(q) ||
                m.category_name.toLowerCase().includes(q)
            );
        });
    }, [matrix, matrixSearch, matrixLineFilter]);

    const pivotData = useMemo(() => {
        const colMap = new Map<number, { id: number; name: string }>();
        const empMap = new Map<
            number,
            {
                employee_id: number;
                employee_code: string;
                employee_name: string;
                department_name: string;
                skills: Record<number, { level: number; score: number }>;
            }
        >();

        for (const m of filteredMatrix) {
            if (!colMap.has(m.skill_category_id)) {
                colMap.set(m.skill_category_id, { id: m.skill_category_id, name: m.category_name });
            }
            let entry = empMap.get(m.employee_id);
            if (!entry) {
                entry = {
                    employee_id: m.employee_id,
                    employee_code: m.employee_code,
                    employee_name: m.employee_name,
                    department_name: m.employee_department_name,
                    skills: {},
                };
                empMap.set(m.employee_id, entry);
            }
            entry.skills[m.skill_category_id] = {
                level: m.current_level,
                score: Number.parseFloat(m.current_score) || 0,
            };
        }

        const columns = Array.from(colMap.values()).sort((a, b) =>
            a.name.localeCompare(b.name, 'id', { numeric: true }),
        );
        const rows = Array.from(empMap.values())
            .map((e) => {
                const vals = Object.values(e.skills);
                const avg =
                    vals.length > 0 ? vals.reduce((acc, v) => acc + v.score, 0) / vals.length : 0;
                return { ...e, avgScore: avg, overallGrade: gradeFromAvgScore(avg) };
            })
            .sort((a, b) =>
                a.department_name.localeCompare(b.department_name, 'id', { numeric: true }) ||
                a.employee_name.localeCompare(b.employee_name, 'id'),
            );

        return { columns, rows };
    }, [filteredMatrix]);

    const modalSkills = useMemo(() => {
        if (!asmDeptFilter) return skillCategories;
        return skillCategories.filter(
            (c) => c.department_id == null || String(c.department_id) === asmDeptFilter,
        );
    }, [skillCategories, asmDeptFilter]);

    const selectedRatingsCount = useMemo(
        () => Object.values(asmRatings).filter((v) => v >= 1 && v <= 4).length,
        [asmRatings],
    );

    function openBatchModalForEmployee(empId: number | null, empLabel: string | null) {
        setAsmEmpId(empId);
        setAsmEmpLabel(empLabel);
        const preset: Record<number, number> = {};
        if (empId !== null) {
            for (const m of matrix) {
                if (m.employee_id === empId && m.current_level >= 1 && m.current_level <= 4) {
                    preset[m.skill_category_id] = m.current_level;
                }
            }
        }
        setAsmRatings(preset);
        setAsmNotes('');
        setAsmLink('');
        setAsmEvidence(null);
        setAsmModal(true);
    }

    function handleSelectAsmEmployee(id: number | null, lbl: string | null) {
        setAsmEmpId(id);
        setAsmEmpLabel(lbl);
        if (id !== null) {
            const preset: Record<number, number> = {};
            for (const m of matrix) {
                if (m.employee_id === id && m.current_level >= 1 && m.current_level <= 4) {
                    preset[m.skill_category_id] = m.current_level;
                }
            }
            setAsmRatings(preset);
        }
    }

    function toggleSkillGrade(catId: number, lvl: number) {
        setAsmRatings((prev) => {
            const next = { ...prev };
            if (next[catId] === lvl) {
                delete next[catId];
            } else {
                next[catId] = lvl;
            }
            return next;
        });
    }

    function switchTab(tab: string) {
        router.get('/ie', { month, tab }, { preserveState: true, preserveScroll: true });
    }

    function submitBatchAssessment(e: FormEvent) {
        e.preventDefault();
        if (!asmEmpId || selectedRatingsCount === 0) return;
        const ratingsArr = Object.entries(asmRatings)
            .filter(([, lvl]) => lvl >= 1 && lvl <= 4)
            .map(([cid, lvl]) => ({ skill_category_id: Number(cid), new_level: lvl }));

        const fd = new FormData();
        fd.append('employee_id', String(asmEmpId));
        fd.append('assessment_date', asmDate);
        fd.append('ratings_json', JSON.stringify(ratingsArr));
        if (asmNotes.trim()) fd.append('evidence_notes', asmNotes.trim());
        if (asmLink.trim()) fd.append('training_link', asmLink.trim());
        if (canVerify && asmAutoVerify) fd.append('auto_verify', '1');
        if (asmEvidence) fd.append('evidence_file', asmEvidence);

        router.post('/ie/assessments/batch', fd, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setAsmModal(false);
                setAsmRatings({});
                setAsmNotes('');
                setAsmLink('');
                setAsmEvidence(null);
            },
        });
    }

    function submitImportMatrix(e: FormEvent) {
        e.preventDefault();
        if (!importFile || importing) return;
        setImporting(true);
        const progressKey = importProg.start(
            'Mengimpor Skill Matrix IE',
            `Mengunggah ${importFile.name}...`,
        );
        const fd = new FormData();
        fd.append('matrix_file', importFile);
        if (importDeptId) fd.append('department_id', importDeptId);
        if (importDate) fd.append('assessment_date', importDate);
        fd.append('progress_key', progressKey);

        router.post('/ie/matrix/import', fd, {
            forceFormData: true,
            preserveScroll: true,
            onProgress: importProg.onUploadProgress,
            onSuccess: () => {
                setImportModal(false);
                setImportFile(null);
                setImportFileKey((k) => k + 1);
            },
            onFinish: () => {
                setImporting(false);
                importProg.finish();
            },
        });
    }

    function submitVerify(e: FormEvent) {
        e.preventDefault();
        if (!verifyTarget) return;
        router.post(
            `/ie/assessments/${verifyTarget.id}/verify`,
            { decision: verDecision, notes: verNotes },
            { preserveScroll: true, onSuccess: () => setVerifyTarget(null) },
        );
    }

    function submitSmv(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/ie/smv-standards',
            { ...smvForm, operation_id: Number(smvForm.operation_id) },
            { preserveScroll: true, onSuccess: () => setSmvModal(false) },
        );
    }

    function submitEfficiency(e: FormEvent) {
        e.preventDefault();
        if (!effEmpId) return;
        router.post(
            '/ie/efficiency',
            { employee_id: effEmpId, ...effForm },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setEffModal(false);
                    setEffForm((prev) => ({ ...prev, notes: '' }));
                },
            },
        );
    }

    function submitSkillCategory(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/ie/skill-categories',
            {
                name: catForm.name,
                skill_type: catForm.skill_type,
                department_id: catForm.department_id ? Number(catForm.department_id) : null,
                section_id: null,
                description: catForm.description || null,
                is_active: true,
            },
            {
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    setSkillCatModal(false);
                    setCatForm({
                        name: '',
                        skill_type: 'machine',
                        department_id: '',
                        description: '',
                    });
                },
            },
        );
    }

    const tabs = smvEnabled
        ? [
              { key: 'scores', label: 'Skor IE Kompetensi' },
              { key: 'matrix', label: 'Skill Matrix Aktif' },
              { key: 'assessments', label: 'Riwayat Asesmen Skill' },
              { key: 'efficiency', label: 'Efisiensi SMV' },
              { key: 'standards', label: 'Standar SMV & Kategori' },
          ]
        : [
              { key: 'scores', label: 'Skor IE Kompetensi' },
              { key: 'matrix', label: 'Skill Matrix Aktif' },
              { key: 'assessments', label: 'Riwayat Asesmen Skill' },
              { key: 'standards', label: 'Standar SMV & Kategori' },
          ];

    return (
        <div className="min-h-screen bg-[#F6F7F9] text-slate-900">
            <Head title="Industrial Engineering & Skill Matrix — EPMS" />
            <AppHeader active="ie" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-semibold tracking-[-0.015em] text-slate-900">
                            IE &amp; Matriks Keterampilan (Grade A–D)
                        </h1>
                        <InfoTooltip text="Standar nilai: Grade A = Sangat Baik (100%), B = Baik (75%), C = Cukup (50%), D = Kurang/Helper (25%). Foto/bukti bersifat opsional." />
                    </div>
                    {canManage && (
                        <div className="flex flex-wrap gap-2">
                            <button
                                type="button"
                                onClick={() => openBatchModalForEmployee(null, null)}
                                className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                + Asesmen Skill (A–D)
                            </button>
                            <button
                                type="button"
                                onClick={() => setImportModal(true)}
                                className="inline-flex items-center gap-1.5 rounded-lg border border-[#C7DCF5] bg-[#EEF4FC] px-3 py-2 text-xs font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                            >
                                <Upload className="h-3.5 w-3.5" aria-hidden="true" />
                                Import Excel/CSV
                            </button>
                            {smvEnabled && (
                                <button
                                    type="button"
                                    onClick={() => setEffModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    + Catat Efisiensi SMV
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => setSmvModal(true)}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                + Standar SMV
                            </button>
                            <button
                                type="button"
                                onClick={() => setSkillCatModal(true)}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                + Kategori Skill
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
                    {tabs.map((t) => (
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

                {activeTab === 'matrix' && (() => {
                    const gridLastPage = Math.max(1, Math.ceil(pivotData.rows.length / matrixPageSize));
                    const safeGridPage = Math.min(matrixGridPage, gridLastPage);
                    const gridStart = (safeGridPage - 1) * matrixPageSize;
                    const pagedGridRows = pivotData.rows.slice(
                        gridStart,
                        gridStart + matrixPageSize,
                    );

                    const listLastPage = Math.max(1, Math.ceil(filteredMatrix.length / matrixPageSize));
                    const safeListPage = Math.min(matrixListPage, listLastPage);
                    const listStart = (safeListPage - 1) * matrixPageSize;
                    const pagedListRows = filteredMatrix.slice(
                        listStart,
                        listStart + matrixPageSize,
                    );

                    return (
                    <div className="space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-xs">
                            <div className="flex flex-wrap items-center gap-2.5 flex-1">
                                <div className="relative w-full sm:w-64">
                                    <Search className="pointer-events-none absolute left-2.5 top-2 h-3.5 w-3.5 text-slate-400" />
                                    <input
                                        type="text"
                                        value={matrixSearch}
                                        onChange={(e) => {
                                            setMatrixSearch(e.target.value);
                                            setMatrixGridPage(1);
                                            setMatrixListPage(1);
                                        }}
                                        placeholder="Cari NIK, nama, atau mesin..."
                                        className="w-full rounded-lg border border-slate-300 pl-8 pr-3 py-1.5 text-xs focus:border-[#1E4D8C] focus:outline-none"
                                    />
                                </div>
                                <select
                                    value={matrixLineFilter}
                                    onChange={(e) => {
                                        setMatrixLineFilter(e.target.value);
                                        setMatrixGridPage(1);
                                        setMatrixListPage(1);
                                    }}
                                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                >
                                    <option value="">
                                        Semua Line / Departemen ({matrixLineOptions.length})
                                    </option>
                                    {matrixLineOptions.map((l) => (
                                        <option key={l.id} value={l.id}>
                                            {l.name}
                                        </option>
                                    ))}
                                </select>
                                <select
                                    aria-label="Baris per halaman"
                                    value={matrixPageSize}
                                    onChange={(e) => {
                                        setMatrixPageSize(Number(e.target.value));
                                        setMatrixGridPage(1);
                                        setMatrixListPage(1);
                                    }}
                                    className="rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-xs text-slate-700"
                                >
                                    <option value={15}>15 / hal</option>
                                    <option value={20}>20 / hal</option>
                                    <option value={50}>50 / hal</option>
                                    <option value={100}>100 / hal</option>
                                </select>
                                <span className="text-[11px] text-slate-500">
                                    {matrixLineOptions.length} line · {pivotData.rows.length}{' '}
                                    karyawan · {filteredMatrix.length} entri skill
                                </span>
                            </div>
                            <div className="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs">
                                <button
                                    type="button"
                                    onClick={() => setMatrixView('grid')}
                                    className={`inline-flex items-center gap-1 rounded-md px-2.5 py-1 font-medium cursor-pointer ${
                                        matrixView === 'grid'
                                            ? 'bg-white text-[#1E4D8C] shadow-xs'
                                            : 'text-slate-600 hover:text-slate-900'
                                    }`}
                                >
                                    <Grid3X3 className="h-3.5 w-3.5" aria-hidden="true" />
                                    Matriks Mesin
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setMatrixView('list')}
                                    className={`inline-flex items-center gap-1 rounded-md px-2.5 py-1 font-medium cursor-pointer ${
                                        matrixView === 'list'
                                            ? 'bg-white text-[#1E4D8C] shadow-xs'
                                            : 'text-slate-600 hover:text-slate-900'
                                    }`}
                                >
                                    <List className="h-3.5 w-3.5" aria-hidden="true" />
                                    Daftar Detail
                                </button>
                            </div>
                        </div>

                        {matrixView === 'grid' ? (
                            <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                                <div className="max-h-[60vh] overflow-auto">
                                    <table className="w-full text-left text-xs border-collapse">
                                        <thead className="sticky top-0 z-20 border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500 shadow-[0_1px_0_0_#e2e8f0]">
                                            <tr>
                                                <th className="sticky left-0 z-30 bg-slate-50 px-3 py-2.5 w-10">
                                                    No
                                                </th>
                                                <th className="sticky left-10 z-30 bg-slate-50 px-3 py-2.5 whitespace-nowrap shadow-[1px_0_0_0_#e2e8f0]">
                                                    Karyawan
                                                </th>
                                                <th className="px-3 py-2.5 whitespace-nowrap">
                                                    Line / Dept
                                                </th>
                                                {pivotData.columns.map((col) => (
                                                    <th
                                                        key={col.id}
                                                        className="px-2 py-2.5 text-center whitespace-nowrap"
                                                    >
                                                        {col.name}
                                                    </th>
                                                ))}
                                                <th className="px-3 py-2.5 text-center whitespace-nowrap">
                                                    Rata-rata
                                                </th>
                                                <th className="px-3 py-2.5 text-center whitespace-nowrap">
                                                    Grade
                                                </th>
                                                {canManage && (
                                                    <th className="px-3 py-2.5 text-right whitespace-nowrap">
                                                        Aksi
                                                    </th>
                                                )}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {pagedGridRows.length === 0 ? (
                                                <tr>
                                                    <td
                                                        colSpan={pivotData.columns.length + (canManage ? 6 : 5)}
                                                        className="px-4 py-8 text-center text-slate-400"
                                                    >
                                                        Belum ada data Skill Matrix. Klik &ldquo;+
                                                        Asesmen Skill (A–D)&rdquo; atau &ldquo;Import
                                                        Excel/CSV&rdquo;.
                                                    </td>
                                                </tr>
                                            ) : (
                                                pagedGridRows.map((row, idx) => (
                                                    <tr
                                                        key={row.employee_id}
                                                        className="group hover:bg-slate-50"
                                                    >
                                                        <td className="sticky left-0 z-10 bg-white group-hover:bg-slate-50 px-3 py-2 font-mono text-slate-400">
                                                            {gridStart + idx + 1}
                                                        </td>
                                                        <td className="sticky left-10 z-10 bg-white group-hover:bg-slate-50 px-3 py-2 whitespace-nowrap shadow-[1px_0_0_0_#f1f5f9]">
                                                            <div className="font-medium text-slate-900">
                                                                {row.employee_name}
                                                            </div>
                                                            <div className="font-mono text-[10px] text-slate-500">
                                                                {row.employee_code}
                                                            </div>
                                                        </td>
                                                        <td className="px-3 py-2 whitespace-nowrap text-slate-600">
                                                            {row.department_name}
                                                        </td>
                                                        {pivotData.columns.map((col) => {
                                                            const cell = row.skills[col.id];
                                                            return (
                                                                <td
                                                                    key={col.id}
                                                                    className="px-2 py-2 text-center"
                                                                >
                                                                    {cell ? (
                                                                        <span
                                                                            className={`inline-flex h-6 w-6 items-center justify-center rounded-md border font-mono text-[11px] font-bold ${skillGradeBadgeClass(
                                                                                cell.level,
                                                                            )}`}
                                                                        >
                                                                            {skillGradeLabel(cell.level)}
                                                                        </span>
                                                                    ) : (
                                                                        <span className="text-slate-300">
                                                                            —
                                                                        </span>
                                                                    )}
                                                                </td>
                                                            );
                                                        })}
                                                        <td className="px-3 py-2 text-center font-mono font-semibold text-slate-700">
                                                            {row.avgScore.toFixed(1)}%
                                                        </td>
                                                        <td className="px-3 py-2 text-center">
                                                            <span
                                                                className={`inline-flex items-center rounded-md border px-2 py-0.5 font-mono text-[11px] font-bold ${skillGradeBadgeClass(
                                                                    row.overallGrade,
                                                                )}`}
                                                            >
                                                                {skillGradeLabel(row.overallGrade)}
                                                            </span>
                                                        </td>
                                                        {canManage && (
                                                            <td className="px-3 py-2 text-right whitespace-nowrap">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        openBatchModalForEmployee(
                                                                            row.employee_id,
                                                                            `${row.employee_code} — ${row.employee_name}`,
                                                                        )
                                                                    }
                                                                    className="inline-flex items-center gap-1 rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                                                >
                                                                    <PencilLine
                                                                        className="h-3 w-3"
                                                                        aria-hidden="true"
                                                                    />
                                                                    Nilai
                                                                </button>
                                                            </td>
                                                        )}
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                                {pivotData.rows.length > 0 && (
                                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-50/80 px-4 py-2.5 text-xs text-slate-600">
                                        <span>
                                            Menampilkan <strong>{gridStart + 1}</strong>–
                                            <strong>
                                                {Math.min(
                                                    gridStart + matrixPageSize,
                                                    pivotData.rows.length,
                                                )}
                                            </strong>{' '}
                                            dari <strong>{pivotData.rows.length}</strong> karyawan
                                        </span>
                                        <div className="flex items-center gap-1.5">
                                            <button
                                                type="button"
                                                disabled={safeGridPage <= 1}
                                                onClick={() => setMatrixGridPage(1)}
                                                className="rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                            >
                                                « Awal
                                            </button>
                                            <button
                                                type="button"
                                                disabled={safeGridPage <= 1}
                                                onClick={() =>
                                                    setMatrixGridPage((p) => Math.max(1, p - 1))
                                                }
                                                className="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                            >
                                                Sebelumnya
                                            </button>
                                            <span className="font-mono text-[11px] px-1.5">
                                                Hal {safeGridPage} / {gridLastPage}
                                            </span>
                                            <button
                                                type="button"
                                                disabled={safeGridPage >= gridLastPage}
                                                onClick={() =>
                                                    setMatrixGridPage((p) =>
                                                        Math.min(gridLastPage, p + 1),
                                                    )
                                                }
                                                className="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                            >
                                                Berikutnya
                                            </button>
                                            <button
                                                type="button"
                                                disabled={safeGridPage >= gridLastPage}
                                                onClick={() => setMatrixGridPage(gridLastPage)}
                                                className="rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                            >
                                                Akhir »
                                            </button>
                                        </div>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                                <div className="max-h-[60vh] overflow-auto">
                                    <table className="w-full text-left text-xs">
                                        <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500 shadow-[0_1px_0_0_#e2e8f0]">
                                            <tr>
                                                <th className="px-4 py-2.5">Karyawan</th>
                                                <th className="px-4 py-2.5">Line / Dept</th>
                                                <th className="px-4 py-2.5">Kompetensi</th>
                                                <th className="px-4 py-2.5">Grade / Skor</th>
                                                <th className="px-4 py-2.5">Tanggal Asesmen</th>
                                                {canManage && (
                                                    <th className="px-4 py-2.5 text-right">Aksi</th>
                                                )}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {pagedListRows.length === 0 ? (
                                                <tr>
                                                    <td
                                                        colSpan={canManage ? 6 : 5}
                                                        className="px-4 py-8 text-center text-slate-400"
                                                    >
                                                        Belum ada catatan Skill Matrix terverifikasi.
                                                    </td>
                                                </tr>
                                            ) : (
                                                pagedListRows.map((m) => (
                                                    <tr key={m.id} className="hover:bg-slate-50">
                                                        <td className="px-4 py-2.5">
                                                            {m.employee_name} ({m.employee_code})
                                                        </td>
                                                        <td className="px-4 py-2.5 text-slate-600">
                                                            {m.employee_department_name}
                                                        </td>
                                                        <td className="px-4 py-2.5">
                                                            <span className="font-medium text-slate-900">
                                                                {m.category_name}
                                                            </span>{' '}
                                                            <span className="text-[11px] text-slate-500">
                                                                ({skillTypeLabel(m.skill_type)})
                                                            </span>
                                                        </td>
                                                        <td className="px-4 py-2.5 font-mono">
                                                            <span
                                                                className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[11px] font-bold ${skillGradeBadgeClass(
                                                                    m.current_level,
                                                                )}`}
                                                            >
                                                                Grade {skillGradeLabel(m.current_level)}
                                                            </span>{' '}
                                                            <span className="text-slate-600">
                                                                ({m.current_score}%)
                                                            </span>
                                                        </td>
                                                        <td className="px-4 py-2.5 font-mono">
                                                            {formatDateId(m.last_assessed_at)}
                                                        </td>
                                                        {canManage && (
                                                            <td className="px-4 py-2.5 text-right">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setDeleteTarget({
                                                                            url: `/ie/matrix/${m.id}/delete`,
                                                                            title: 'Hapus Entri Skill Matrix',
                                                                            description: `Hapus kompetensi "${m.category_name}" (Grade ${skillGradeLabel(m.current_level)}) milik ${m.employee_name} (${m.employee_code}) beserta riwayat asesmennya?`,
                                                                        })
                                                                    }
                                                                    className="inline-flex items-center gap-1 rounded-md border border-red-200 bg-red-50/70 px-2 py-1 text-[11px] font-medium text-red-700 hover:bg-red-100 cursor-pointer"
                                                                >
                                                                    <Trash2
                                                                        className="h-3 w-3"
                                                                        aria-hidden="true"
                                                                    />
                                                                    Hapus
                                                                </button>
                                                            </td>
                                                        )}
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                                {filteredMatrix.length > 0 && (
                                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-50/80 px-4 py-2.5 text-xs text-slate-600">
                                        <span>
                                            Menampilkan <strong>{listStart + 1}</strong>–
                                            <strong>
                                                {Math.min(
                                                    listStart + matrixPageSize,
                                                    filteredMatrix.length,
                                                )}
                                            </strong>{' '}
                                            dari <strong>{filteredMatrix.length}</strong> entri skill
                                        </span>
                                        <div className="flex items-center gap-1.5">
                                            <button
                                                type="button"
                                                disabled={safeListPage <= 1}
                                                onClick={() => setMatrixListPage(1)}
                                                className="rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                            >
                                                « Awal
                                            </button>
                                            <button
                                                type="button"
                                                disabled={safeListPage <= 1}
                                                onClick={() =>
                                                    setMatrixListPage((p) => Math.max(1, p - 1))
                                                }
                                                className="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                            >
                                                Sebelumnya
                                            </button>
                                            <span className="font-mono text-[11px] px-1.5">
                                                Hal {safeListPage} / {listLastPage}
                                            </span>
                                            <button
                                                type="button"
                                                disabled={safeListPage >= listLastPage}
                                                onClick={() =>
                                                    setMatrixListPage((p) =>
                                                        Math.min(listLastPage, p + 1),
                                                    )
                                                }
                                                className="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                            >
                                                Berikutnya
                                            </button>
                                            <button
                                                type="button"
                                                disabled={safeListPage >= listLastPage}
                                                onClick={() => setMatrixListPage(listLastPage)}
                                                className="rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                            >
                                                Akhir »
                                            </button>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                    );
                })()}

                {activeTab === 'assessments' && (() => {
                    const asmPerPage = 25;
                    const asmLastPage = Math.max(1, Math.ceil(assessments.length / asmPerPage));
                    const safeAsmPage = Math.min(asmPage, asmLastPage);
                    const asmStart = (safeAsmPage - 1) * asmPerPage;
                    const pagedAssessments = assessments.slice(asmStart, asmStart + asmPerPage);
                    return (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                        <div className="max-h-[60vh] overflow-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500 shadow-[0_1px_0_0_#e2e8f0]">
                                    <tr>
                                        <th className="px-4 py-2.5">Tanggal</th>
                                        <th className="px-4 py-2.5">Karyawan</th>
                                        <th className="px-4 py-2.5">Kompetensi &amp; Perubahan</th>
                                        <th className="px-4 py-2.5">Status</th>
                                        <th className="px-4 py-2.5 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {pagedAssessments.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={5}
                                                className="px-4 py-8 text-center text-slate-400"
                                            >
                                                Belum ada riwayat asesmen skill.
                                            </td>
                                        </tr>
                                    ) : (
                                        pagedAssessments.map((a) => (
                                            <tr key={a.id} className="hover:bg-slate-50">
                                                <td className="px-4 py-2.5 font-mono">
                                                    {formatDateId(a.assessment_date)}
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    {a.employee_name} ({a.employee_code})
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <span className="font-medium text-slate-900">
                                                        {a.category_name}
                                                    </span>{' '}
                                                    ·{' '}
                                                    <span className="font-mono font-semibold">
                                                        {skillGradeLabel(a.previous_level)} &rarr;{' '}
                                                        {skillGradeLabel(a.new_level)}
                                                    </span>{' '}
                                                    <span className="font-mono text-slate-500">
                                                        ({a.new_score}%)
                                                    </span>
                                                    {a.evidence_notes && (
                                                        <div className="mt-0.5 text-[11px] text-slate-500 truncate max-w-md">
                                                            {a.evidence_notes}
                                                        </div>
                                                    )}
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
                                                <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                                                    {a.has_evidence && (
                                                        <a
                                                            href={`/ie/assessments/${a.id}/evidence`}
                                                            className="text-[#1E4D8C] hover:underline"
                                                        >
                                                            Bukti
                                                        </a>
                                                    )}
                                                    {canVerify &&
                                                        a.verification_status === 'pending' && (
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    setVerifyTarget({
                                                                        id: a.id,
                                                                        employee_name: a.employee_name,
                                                                        summary: `${a.category_name} · ${skillGradeLabel(a.previous_level)} → ${skillGradeLabel(a.new_level)} (${formatDateId(a.assessment_date)})`,
                                                                    });
                                                                    setVerNotes('');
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
                                                                    url: `/ie/assessments/${a.id}/delete`,
                                                                    title: 'Hapus Riwayat Asesmen Skill',
                                                                    description: `Hapus asesmen "${a.category_name}" (Grade ${skillGradeLabel(a.new_level)}) untuk ${a.employee_name} pada ${formatDateId(a.assessment_date)}? Skill Matrix akan disinkronkan ulang otomatis.`,
                                                                })
                                                            }
                                                            className="inline-flex items-center gap-1 rounded border border-red-200 bg-red-50/70 px-2 py-0.5 text-[11px] font-medium text-red-700 hover:bg-red-100 cursor-pointer"
                                                        >
                                                            <Trash2
                                                                className="h-3 w-3"
                                                                aria-hidden="true"
                                                            />
                                                            Hapus
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                        {assessments.length > asmPerPage && (
                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-50/80 px-4 py-2.5 text-xs text-slate-600">
                                <span>
                                    Menampilkan <strong>{asmStart + 1}</strong>–
                                    <strong>
                                        {Math.min(asmStart + asmPerPage, assessments.length)}
                                    </strong>{' '}
                                    dari <strong>{assessments.length}</strong> riwayat asesmen
                                </span>
                                <div className="flex items-center gap-1.5">
                                    <button
                                        type="button"
                                        disabled={safeAsmPage <= 1}
                                        onClick={() => setAsmPage((p) => Math.max(1, p - 1))}
                                        className="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                    >
                                        Sebelumnya
                                    </button>
                                    <span className="font-mono text-[11px] px-1.5">
                                        Hal {safeAsmPage} / {asmLastPage}
                                    </span>
                                    <button
                                        type="button"
                                        disabled={safeAsmPage >= asmLastPage}
                                        onClick={() =>
                                            setAsmPage((p) => Math.min(asmLastPage, p + 1))
                                        }
                                        className="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                    >
                                        Berikutnya
                                    </button>
                                </div>
                            </div>
                        )}
                    </div>
                    );
                })()}

                {activeTab === 'efficiency' && smvEnabled && (
                    <div className="space-y-3">
                        {canManage && (
                            <div className="flex flex-wrap gap-2">
                                <button
                                    type="button"
                                    onClick={() => router.post('/ie/efficiency/sync-production', { month })}
                                    className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                >
                                    Sinkronkan Efisiensi SMV dari Produksi ({month})
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setEffModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    + Catat Efisiensi Manual
                                </button>
                            </div>
                        )}
                        <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-4 py-2.5">Tanggal</th>
                                        <th className="px-4 py-2.5">Karyawan</th>
                                        <th className="px-4 py-2.5">Earned / Tersedia</th>
                                        <th className="px-4 py-2.5">Efisiensi (%)</th>
                                        <th className="px-4 py-2.5">Referensi</th>
                                        {canManage && (
                                            <th className="px-4 py-2.5 text-right">Aksi</th>
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {efficiencies.map((ef) => (
                                        <tr key={ef.id}>
                                            <td className="px-4 py-2.5 font-mono">
                                                {formatDateId(ef.period_date)}
                                            </td>
                                            <td className="px-4 py-2.5">
                                                {ef.employee_name} ({ef.employee_code})
                                            </td>
                                            <td className="px-4 py-2.5 font-mono">
                                                {ef.earned_minutes} / {ef.available_minutes}
                                            </td>
                                            <td className="px-4 py-2.5 font-mono font-bold">
                                                {ef.efficiency_pct}%
                                            </td>
                                            <td className="px-4 py-2.5 font-mono text-slate-500">
                                                {ef.source_reference}
                                            </td>
                                            {canManage && (
                                                <td className="px-4 py-2.5 text-right">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setDeleteTarget({
                                                                url: `/ie/efficiency/${ef.id}/delete`,
                                                                title: 'Hapus Catatan Efisiensi SMV',
                                                                description: `Hapus catatan efisiensi ${ef.efficiency_pct}% milik ${ef.employee_name} pada ${formatDateId(ef.period_date)}?`,
                                                            })
                                                        }
                                                        className="inline-flex items-center gap-1 rounded border border-red-200 bg-red-50/70 px-2 py-0.5 text-[11px] font-medium text-red-700 hover:bg-red-100 cursor-pointer"
                                                    >
                                                        <Trash2
                                                            className="h-3 w-3"
                                                            aria-hidden="true"
                                                        />
                                                        Hapus
                                                    </button>
                                                </td>
                                            )}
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
                            <div className="flex items-center justify-between">
                                <h3 className="font-bold">Standar SMV Terbaru</h3>
                                {canManage && (
                                    <button
                                        type="button"
                                        onClick={() => setSmvModal(true)}
                                        className="rounded-md border border-slate-300 px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                    >
                                        + Publikasi SMV
                                    </button>
                                )}
                            </div>
                            {smvStandards.length === 0 ? (
                                <p className="text-slate-400 py-2">Belum ada standar SMV.</p>
                            ) : (
                                <div className="divide-y divide-slate-100">
                                    {smvStandards.map((s) => (
                                        <div
                                            key={s.id}
                                            className="py-2 flex items-center justify-between gap-2"
                                        >
                                            <span className="font-mono">
                                                {s.operation_code} · {s.style_code} · {s.smv_minutes}m
                                                (v{s.version})
                                            </span>
                                            {canManage && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setDeleteTarget({
                                                            url: `/ie/smv-standards/${s.id}/delete`,
                                                            title: 'Hapus Standar SMV',
                                                            description: `Hapus standar SMV ${s.operation_code} · ${s.style_code} (${s.smv_minutes}m, v${s.version})?`,
                                                        })
                                                    }
                                                    className="inline-flex items-center gap-1 rounded border border-red-200 bg-red-50/70 px-2 py-0.5 text-[11px] font-medium text-red-700 hover:bg-red-100 cursor-pointer"
                                                >
                                                    <Trash2
                                                        className="h-3 w-3"
                                                        aria-hidden="true"
                                                    />
                                                    Hapus
                                                </button>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-2">
                            <div className="flex items-center justify-between">
                                <h3 className="font-bold">Kategori Skill Matrix (A–D)</h3>
                                {canManage && (
                                    <button
                                        type="button"
                                        onClick={() => setSkillCatModal(true)}
                                        className="rounded-md border border-slate-300 px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                    >
                                        + Kategori Skill
                                    </button>
                                )}
                            </div>
                            <div className="divide-y divide-slate-100">
                                {skillCategories.map((c) => (
                                    <div
                                        key={c.id}
                                        className="py-2 flex flex-wrap items-center justify-between gap-2"
                                    >
                                        <span className="font-medium text-slate-900">
                                            {c.name}
                                        </span>
                                        <div className="flex items-center gap-1.5 text-[11px]">
                                            {c.department_name && (
                                                <span className="rounded-md border border-[#C7DCF5] bg-[#EEF4FC] px-2 py-0.5 font-medium text-[#1E4D8C]">
                                                    {c.department_name}
                                                </span>
                                            )}
                                            <span className="rounded-md bg-slate-100 px-2 py-0.5 text-slate-600">
                                                {skillTypeLabel(c.skill_type)}
                                            </span>
                                            {canManage && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setDeleteTarget({
                                                            url: `/ie/skill-categories/${c.id}/delete`,
                                                            title: 'Hapus Kategori Skill',
                                                            description: `Hapus kategori "${c.name}"? Jika sudah dipakai pada riwayat penilaian, kategori akan dinonaktifkan (arsip) agar skor lama tetap utuh.`,
                                                        })
                                                    }
                                                    className="inline-flex items-center gap-1 rounded border border-red-200 bg-red-50/70 px-1.5 py-0.5 text-[11px] font-medium text-red-700 hover:bg-red-100 cursor-pointer"
                                                    title="Hapus kategori"
                                                >
                                                    <Trash2
                                                        className="h-3 w-3"
                                                        aria-hidden="true"
                                                    />
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                )}
            </main>

            {/* MODAL 1: Multi-Skill Batch Assessment (Grade A–D, optional photo & notes) */}
            <Modal
                open={asmModal}
                onClose={() => setAsmModal(false)}
                size="lg"
                title="Catat Asesmen Skill (Grade A–D)"
                subtitle="Pilih karyawan lalu klik nilai A, B, C, atau D pada satu atau banyak mesin/kompetensi sekaligus."
            >
                <form onSubmit={submitBatchAssessment} className="space-y-3.5">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Karyawan *</label>
                            <EmployeePicker
                                value={asmEmpId}
                                selectedLabel={asmEmpLabel}
                                onChange={handleSelectAsmEmployee}
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Tanggal Uji *{' '}
                                <span className="text-[10px] font-normal text-slate-500">
                                    (dd/mm/yyyy)
                                </span>
                            </label>
                            <DateInputDdMmYyyy required value={asmDate} onChange={setAsmDate} />
                        </div>
                    </div>

                    <div className="rounded-xl border border-slate-200 bg-slate-50/60 p-3 space-y-2.5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <p className="text-xs font-semibold text-slate-800">
                                    Penilaian Kompetensi / Mesin ({selectedRatingsCount} dipilih)
                                </p>
                                <p className="text-[11px] text-slate-500">
                                    A = Sangat Baik (100%) · B = Baik (75%) · C = Cukup (50%) · D =
                                    Kurang/Helper (25%)
                                </p>
                            </div>
                            <select
                                value={asmDeptFilter}
                                onChange={(e) => setAsmDeptFilter(e.target.value)}
                                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-[11px]"
                            >
                                <option value="">Semua Departemen KPI</option>
                                {kpiDeptOptions.map((d) => (
                                    <option key={d.id} value={d.id}>
                                        {d.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div className="max-h-56 overflow-y-auto divide-y divide-slate-200/70 rounded-lg border border-slate-200 bg-white">
                            {modalSkills.length === 0 ? (
                                <p className="px-3 py-4 text-center text-xs text-slate-400">
                                    Belum ada kategori skill untuk departemen ini.
                                </p>
                            ) : (
                                modalSkills.map((c) => {
                                    const chosen = asmRatings[c.id] ?? 0;
                                    return (
                                        <div
                                            key={c.id}
                                            className="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                                        >
                                            <div className="min-w-0">
                                                <span className="text-xs font-medium text-slate-900">
                                                    {c.name}
                                                </span>
                                                {c.department_name && (
                                                    <span className="ml-1.5 text-[10px] text-slate-400">
                                                        {c.department_name}
                                                    </span>
                                                )}
                                            </div>
                                            <div className="flex items-center gap-1">
                                                {GRADE_PILLS.map((g) => {
                                                    const active = chosen === g.level;
                                                    return (
                                                        <button
                                                            key={g.level}
                                                            type="button"
                                                            onClick={() =>
                                                                toggleSkillGrade(c.id, g.level)
                                                            }
                                                            className={`h-7 w-8 rounded-md border font-mono text-xs font-bold transition-colors cursor-pointer ${
                                                                active
                                                                    ? g.activeCls
                                                                    : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-100'
                                                            }`}
                                                        >
                                                            {g.label}
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    );
                                })
                            )}
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">
                                Keterangan Hasil Training (Opsional)
                            </label>
                            <input
                                type="text"
                                value={asmNotes}
                                onChange={(e) => setAsmNotes(e.target.value)}
                                placeholder="Contoh: Lulus uji mesin obras & overdeck..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Link Dokumentasi Training (Opsional)
                            </label>
                            <input
                                type="text"
                                value={asmLink}
                                onChange={(e) => setAsmLink(e.target.value)}
                                placeholder="https://drive.google.com/..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 items-center">
                        <div>
                            <label className="block font-medium mb-1">
                                Lampiran Foto / PDF (Opsional)
                            </label>
                            <input
                                type="file"
                                accept=".pdf,.jpg,.jpeg,.png"
                                onChange={(e) => setAsmEvidence(e.target.files?.[0] ?? null)}
                                className="w-full text-xs text-slate-600 file:mr-2.5 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-2.5 file:py-1.5 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                            />
                        </div>
                        {canVerify && (
                            <label className="flex items-center gap-2 text-xs cursor-pointer pt-4">
                                <input
                                    type="checkbox"
                                    checked={asmAutoVerify}
                                    onChange={(e) => setAsmAutoVerify(e.target.checked)}
                                    className="rounded border-slate-300"
                                />
                                <span>Verifikasi Langsung (Masuk Matrix &amp; Skor IE)</span>
                            </label>
                        )}
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setAsmModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={!asmEmpId || selectedRatingsCount === 0}
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer disabled:opacity-50"
                        >
                            Simpan ({selectedRatingsCount} Skill)
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 1B: Import Skill Matrix Excel / CSV */}
            <Modal
                open={importModal}
                onClose={() => {
                    if (!importing) {
                        setImportModal(false);
                        setImportFile(null);
                        setImportFileKey((k) => k + 1);
                    }
                }}
                size="md"
                title="Import Skill Matrix (Excel / CSV)"
                subtitle="Mendukung workbook multi-sheet (Line 2–16) maupun CSV dengan kolom NIK & jenis mesin (Jarum 1, Jarum 2, Obras, Overdeck, Daco, Make Up, Bartack, Pasang Kancing, Lubang Kancing)."
            >
                <form onSubmit={submitImportMatrix} className="space-y-3.5">
                    <div>
                        <label className="block font-medium mb-1">
                            File Skill Matrix (.xlsx / .xls / .csv) *
                        </label>
                        <input
                            key={importFileKey}
                            type="file"
                            required
                            accept=".xlsx,.xls,.csv,.txt"
                            onChange={(e) => setImportFile(e.target.files?.[0] ?? null)}
                            className="w-full text-xs text-slate-600 file:mr-2.5 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-2.5 file:py-1.5 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                        />
                        {errors.matrix_file && (
                            <p className="mt-1.5 text-xs text-red-600">{errors.matrix_file}</p>
                        )}
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">
                                Departemen KPI Default
                            </label>
                            <select
                                value={importDeptId}
                                onChange={(e) => setImportDeptId(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5"
                            >
                                <option value="">Otomatis (Sewing)</option>
                                {kpiDeptOptions.map((d) => (
                                    <option key={d.id} value={d.id}>
                                        {d.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Tanggal Default{' '}
                                <span className="text-[10px] font-normal text-slate-500">
                                    (jika tidak ada di file)
                                </span>
                            </label>
                            <DateInputDdMmYyyy value={importDate} onChange={setImportDate} />
                        </div>
                    </div>
                    <div className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-[11px] text-slate-600">
                        Kategori mesin yang belum ada di master otomatis dibuatkan. Nilai yang
                        sudah sama tidak diduplikasi (aman diimpor ulang).
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            disabled={importing}
                            onClick={() => {
                                setImportModal(false);
                                setImportFile(null);
                                setImportFileKey((k) => k + 1);
                            }}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={!importFile || importing}
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer disabled:opacity-50"
                        >
                            {importing ? 'Mengimpor...' : 'Mulai Import'}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 2: Verify Skill Assessment */}
            <Modal
                open={verifyTarget !== null}
                onClose={() => setVerifyTarget(null)}
                size="sm"
                title={
                    verifyTarget
                        ? `Verifikasi Asesmen #${verifyTarget.id} (${verifyTarget.employee_name})`
                        : ''
                }
                subtitle={verifyTarget?.summary}
            >
                {verifyTarget && (
                    <form onSubmit={submitVerify} className="space-y-3.5">
                        <div>
                            <label className="block font-medium mb-1">Keputusan Verifikasi *</label>
                            <select
                                value={verDecision}
                                onChange={(e) => setVerDecision(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="verified">Terverifikasi (Update Skill Matrix)</option>
                                <option value="rejected">Ditolak</option>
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
                                value={verNotes}
                                onChange={(e) => setVerNotes(e.target.value)}
                                placeholder="Catatan verifikasi IE..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setVerifyTarget(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                Konfirmasi
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* MODAL 3: Publish SMV Standard */}
            <Modal
                open={smvModal}
                onClose={() => setSmvModal(false)}
                size="md"
                title="Publikasikan Standar SMV"
                subtitle="Standar SMV yang diterbitkan berlaku efektif mulai tanggal yang ditetapkan."
            >
                <form onSubmit={submitSmv} className="space-y-3.5">
                    <div>
                        <label className="block font-medium mb-1">Operasi *</label>
                        <select
                            required
                            value={smvForm.operation_id}
                            onChange={(e) => setSmvForm({ ...smvForm, operation_id: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                        >
                            {operations.map((op) => (
                                <option key={op.id} value={op.id}>
                                    {op.operation_code} — {op.operation_name} (SMV saat ini:{' '}
                                    {op.standard_smv}m)
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Style Code *</label>
                            <input
                                type="text"
                                required
                                placeholder="STY-2026-01"
                                value={smvForm.style_code}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, style_code: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono uppercase"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">SMV (Menit) *</label>
                            <input
                                type="number"
                                step="0.0001"
                                min={0.01}
                                required
                                value={smvForm.smv_minutes}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, smv_minutes: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>
                    <div>
                        <label className="block font-medium mb-1">Tanggal Berlaku *</label>
                        <DateInputDdMmYyyy
                            required
                            value={smvForm.effective_date}
                            onChange={(v) => setSmvForm({ ...smvForm, effective_date: v })}
                        />
                    </div>
                    <label className="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={smvForm.sync_to_operation}
                            onChange={(e) =>
                                setSmvForm({ ...smvForm, sync_to_operation: e.target.checked })
                            }
                            className="rounded border-slate-300"
                        />
                        <span>Sinkronkan nilai SMV ini ke master operasi produksi</span>
                    </label>
                    <div>
                        <label className="block font-medium mb-1">Catatan Perubahan (Opsional)</label>
                        <input
                            type="text"
                            value={smvForm.notes}
                            onChange={(e) => setSmvForm({ ...smvForm, notes: e.target.value })}
                            placeholder="Alasan pembaruan time study SMV..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setSmvModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Publikasikan
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 4: Record Efficiency */}
            <Modal
                open={effModal}
                onClose={() => setEffModal(false)}
                size="md"
                title="Catat Efisiensi SMV (IE)"
                subtitle="Pencatatan manual hasil time study atau rekonsiliasi efisiensi operator."
            >
                <form onSubmit={submitEfficiency} className="space-y-3.5">
                    <div>
                        <label className="block font-medium mb-1">Operator *</label>
                        <EmployeePicker
                            value={effEmpId}
                            selectedLabel={effEmpLabel}
                            onChange={(id, lbl) => {
                                setEffEmpId(id);
                                setEffEmpLabel(lbl);
                            }}
                        />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Tanggal *</label>
                            <DateInputDdMmYyyy
                                required
                                value={effForm.period_date}
                                onChange={(v) => setEffForm({ ...effForm, period_date: v })}
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Referensi Sumber *</label>
                            <input
                                type="text"
                                required
                                value={effForm.source_reference}
                                onChange={(e) =>
                                    setEffForm({ ...effForm, source_reference: e.target.value })
                                }
                                placeholder="IE_TIME_STUDY"
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Earned Minutes (SMV) *</label>
                            <input
                                type="number"
                                step="0.01"
                                min={0}
                                required
                                value={effForm.earned_minutes}
                                onChange={(e) =>
                                    setEffForm({ ...effForm, earned_minutes: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Available Minutes *</label>
                            <input
                                type="number"
                                step="0.01"
                                min={1}
                                required
                                value={effForm.available_minutes}
                                onChange={(e) =>
                                    setEffForm({ ...effForm, available_minutes: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>
                    {effPreviewPct && (
                        <div className="rounded-lg border border-[#C7DCF5] bg-[#EEF4FC]/70 px-3.5 py-2 flex items-center justify-between text-xs">
                            <span className="font-semibold text-[#1E4D8C]">Pratinjau Efisiensi:</span>
                            <span className="font-mono font-bold text-slate-900">
                                {effPreviewPct}%
                            </span>
                        </div>
                    )}
                    <div>
                        <label className="block font-medium mb-1">Catatan</label>
                        <input
                            type="text"
                            value={effForm.notes}
                            onChange={(e) => setEffForm({ ...effForm, notes: e.target.value })}
                            placeholder="Opsional..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setEffModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Simpan Efisiensi
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 5: Add Skill Category */}
            <Modal
                open={skillCatModal}
                onClose={() => setSkillCatModal(false)}
                size="md"
                title="Tambah Master Kategori Skill"
                subtitle="Definisikan mesin atau kompetensi baru untuk penilaian Skill Matrix (standar A, B, C, dan D)."
            >
                <form onSubmit={submitSkillCategory} className="space-y-3.5">
                    <div>
                        <label className="block font-medium mb-1">Nama Kompetensi / Mesin *</label>
                        <input
                            type="text"
                            required
                            placeholder="Contoh: Jarum 1, Obras, Overdeck, Bartack..."
                            value={catForm.name}
                            onChange={(e) => setCatForm({ ...catForm, name: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Tipe Skill *</label>
                            <select
                                value={catForm.skill_type}
                                onChange={(e) =>
                                    setCatForm({ ...catForm, skill_type: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                            >
                                <option value="machine">Penguasaan Mesin (Machine)</option>
                                <option value="operation">Operasi Pekerjaan (Operation)</option>
                                <option value="quality">Kualitas &amp; Inspeksi (Quality)</option>
                                <option value="technical">Kompetensi Teknis / Alat</option>
                                <option value="administrative">Administrasi &amp; Leadership</option>
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Departemen (Sesuai KPI)</label>
                            <select
                                value={catForm.department_id}
                                onChange={(e) =>
                                    setCatForm({ ...catForm, department_id: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                            >
                                <option value="">-- Lintas Departemen --</option>
                                {kpiDeptOptions.map((d) => (
                                    <option key={d.id} value={d.id}>
                                        {d.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>
                    <div>
                        <label className="block font-medium mb-1">Deskripsi</label>
                        <textarea
                            rows={2}
                            value={catForm.description}
                            onChange={(e) =>
                                setCatForm({ ...catForm, description: e.target.value })
                            }
                            placeholder="Standar kriteria penilaian Grade A, B, C, dan D..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setSkillCatModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Simpan Kategori
                        </button>
                    </div>
                </form>
            </Modal>

            <ConfirmDeleteModal target={deleteTarget} onClose={() => setDeleteTarget(null)} />

            <CircularProgressOverlay
                open={importProg.state.open}
                percent={importProg.state.percent}
                title={importProg.state.title}
                subtitle={importProg.state.subtitle}
                processed={importProg.state.processed}
                total={importProg.state.total}
                currentItem={importProg.state.currentItem}
            />
        </div>
    );
}
