import { Head, Link, router, usePage } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { FormEvent, useEffect, useMemo, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import ConfirmDeleteModal, { type DeleteTarget } from '../../components/ConfirmDeleteModal';
import DateInputDdMmYyyy from '../../components/DateInputDdMmYyyy';
import InfoTooltip from '../../components/InfoTooltip';
import Modal from '../../components/Modal';
import OpScoreBoard, { type OpScoreBoardData, statusBadgeClass, statusLabelId } from '../../components/OpScoreBoard';
import PeriodFilterBar from '../../components/PeriodFilterBar';
import StyleDropdown from '../../components/StyleDropdown';
import { formatDateId } from '../../lib/dateFormat';

interface LineLeaderInfo {
    employee_id: number;
    employee_code: string;
    full_name: string;
    position_name: string;
    role_group: 'manager' | 'chief' | 'spv' | 'as_spv' | 'adm' | 'leader' | string;
    role_label: string;
    employment_status: string;
    duty_kind: string;
}

interface LinePositionBreakdown {
    position_name: string;
    count: number;
}

interface LineAttendanceSummary {
    total_records: number;
    present_count: number;
    late_count: number;
    excused_count: number;
    alpha_count: number;
    attendance_rate_pct: string | null;
}

interface LineStyleSummary {
    style_code: string;
    prod_days: number;
    total_output: number;
    qc_inspections: number;
    qc_defects: number;
}

interface LineMemberRow {
    id: number;
    employee_code: string;
    full_name: string;
    position_name: string;
    role_group: string;
    employment_status: string;
    employment_type: string;
    duty_kind: string;
    join_date: string;
    present_days: number;
    late_days: number;
    excused_days: number;
    alpha_days: number;
    inline_qc_count: number;
    sp_count: number;
}

interface LineMonthlyPoint {
    month_num: number;
    ym: string;
    month_label: string;
    prod_days: number;
    target_output: number;
    actual_output: number;
    target_pct: string | null;
    qc_inspections: number;
    qc_inspected_qty: number;
    qc_defect_qty: number;
    qc_fpy_pct: string | null;
}

interface LineProfileData {
    department_id: number;
    department_code: string;
    department_name: string;
    total_members: number;
    active_count: number;
    probation_count: number;
    contract_count: number;
    all_in_count: number;
    leaders: LineLeaderInfo[];
    position_breakdown: LinePositionBreakdown[];
    attendance_summary: LineAttendanceSummary;
    styles_worked: LineStyleSummary[];
    monthly_trend: LineMonthlyPoint[];
    members: LineMemberRow[];
}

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

interface DefectBreakdownItem {
    code: string;
    group: string;
    label: string;
    qty: number;
    pct: string;
}

interface LineQcSummary {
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
    primary_stage?: string | null;
    finishing_checked_qty?: number;
    finishing_defect_qty?: number;
    finishing_defect_pct?: string | null;
    endline_checked_qty?: number;
    endline_defect_qty?: number;
    endline_defect_pct?: string | null;
    endline_finishing_gap_qty?: number;
}

interface ProdLogRow {
    id: number;
    department_id: number;
    record_date: string;
    department_name: string;
    style_code: string | null;
    target_output: number;
    actual_output: number;
    target_per_slot?: number | null;
    time_slots?: number | null;
    output_source?: string | null;
    standard_manpower: number;
    actual_manpower: number;
    standard_working_minutes: number;
    actual_working_minutes: number;
    rework_qty: number;
    notes: string | null;
}

interface QcLogRow {
    id: number;
    department_id: number;
    employee_id: number | null;
    employee_code: string | null;
    employee_name: string | null;
    inspection_date: string;
    department_name: string;
    stage: string;
    style_code: string | null;
    inspection_qty: number;
    defect_qty: number;
    rework_qty: number;
    defect_category_id: number | null;
    defect_category_name: string | null;
    defect_breakdown_json?: DefectBreakdownItem[] | null;
    notes: string | null;
}

interface ProdLineOption {
    id: number;
    code: string;
    name: string;
    active_employees_count: number;
}

interface LineManpowerSnapshot {
    department_id: number;
    record_date: string;
    standard_manpower: number;
    attended_manpower: number;
    present_count: number;
    late_count: number;
    absent_or_leave_count: number;
    has_attendance_data: boolean;
    line_style_code?: string | null;
    line_style_source?: string | null;
}

interface QcInlineEmployeeOption {
    id: number;
    employee_code: string;
    full_name: string;
    position_name: string | null;
    attendance_status: string | null;
}

interface QcInlineContext {
    department_id: number;
    inspection_date: string;
    line_daily_output: number;
    line_output_records_count: number;
    line_style_code: string | null;
    line_style_source?: string | null;
    total_line_employees: number;
    completed_count: number;
    pending_employees: QcInlineEmployeeOption[];
}

interface PageProps {
    module: 'production' | 'qc';
    canManage: boolean;
    canViewOther: boolean;
    month: string;
    monthLabel: string;
    periodScope: 'monthly' | 'yearly';
    year: number;
    availableYears: number[];
    activeTab: 'overview' | 'scores' | 'members' | 'cross';
    filters: { search: string };
    profile: LineProfileData;
    prodSummary: LineProductionSummary;
    qcSummary: LineQcSummary;
    prodLogs: ProdLogRow[];
    qcLogs: QcLogRow[];
    board: OpScoreBoardData;
    prodLines: ProdLineOption[];
    defectCategories: Array<{ id: number; code: string; name: string; severity: string }>;
    styles: string[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = new Date().toISOString().slice(0, 10);

function pctBarWidth(val: string | null | undefined): string {
    const num = Number(val ?? 0);
    if (!Number.isFinite(num) || num <= 0) return '0%';
    return `${Math.min(100, Math.max(0, num)).toFixed(1)}%`;
}

function qcStageBadge(stage: string): { label: string; cls: string } {
    switch (stage) {
        case 'finishing':
            return {
                label: 'QC Finishing',
                cls: 'border-emerald-200 bg-emerald-50 text-emerald-800',
            };
        case 'endline':
            return {
                label: 'QC Endline',
                cls: 'border-indigo-200 bg-indigo-50 text-indigo-800',
            };
        case 'inline':
            return {
                label: 'QC Inline',
                cls: 'border-sky-200 bg-sky-50 text-sky-800',
            };
        case 'final_aql':
            return {
                label: 'Final AQL',
                cls: 'border-amber-200 bg-amber-50 text-amber-800',
            };
        default:
            return {
                label: stage,
                cls: 'border-slate-200 bg-slate-50 text-slate-700',
            };
    }
}

function roleBadgeStyle(group: string): string {
    switch (group) {
        case 'manager':
        case 'chief':
            return 'bg-indigo-50 text-indigo-800 border-indigo-200';
        case 'spv':
            return 'bg-[#EEF4FC] text-[#1E4D8C] border-[#C7DCF5]';
        case 'as_spv':
            return 'bg-sky-50 text-sky-800 border-sky-200';
        case 'adm':
            return 'bg-amber-50 text-amber-800 border-amber-200';
        case 'leader':
            return 'bg-emerald-50 text-emerald-800 border-emerald-200';
        default:
            return 'bg-slate-100 text-slate-600 border-slate-200';
    }
}

export default function LineProfilePage({
    module,
    canManage,
    canViewOther,
    month,
    monthLabel,
    periodScope,
    year,
    availableYears,
    activeTab,
    filters,
    profile,
    prodSummary,
    qcSummary,
    prodLogs,
    qcLogs,
    board,
    prodLines,
    defectCategories,
    styles,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);

    const isQc = module === 'qc';
    const baseUrl = isQc
        ? `/qc/lines/${profile.department_id}`
        : `/production/lines/${profile.department_id}`;
    const listUrl = isQc ? '/qc' : '/production';
    const otherUrl = isQc
        ? `/production/lines/${profile.department_id}`
        : `/qc/lines/${profile.department_id}`;

    const periodQuery = { scope: periodScope, month, year };

    function switchTab(nextTab: 'overview' | 'scores' | 'members' | 'cross') {
        router.get(
            baseUrl,
            { ...periodQuery, tab: nextTab },
            { preserveState: true, preserveScroll: true },
        );
    }

    function switchLine(nextDeptId: string) {
        if (!nextDeptId || Number(nextDeptId) === profile.department_id) return;
        const target = isQc ? `/qc/lines/${nextDeptId}` : `/production/lines/${nextDeptId}`;
        router.get(target, { ...periodQuery, tab: activeTab }, { preserveScroll: false });
    }

    // Leadership slots: always show Mgr/Chief if assigned, plus explicit Spv, As. Spv, ADM slots
    const leadershipSlots = useMemo(() => {
        const mgrs = profile.leaders.filter(
            (l) => l.role_group === 'manager' || l.role_group === 'chief',
        );
        const spvs = profile.leaders.filter((l) => l.role_group === 'spv');
        const asSpvs = profile.leaders.filter((l) => l.role_group === 'as_spv');
        const adms = profile.leaders.filter((l) => l.role_group === 'adm');
        const others = profile.leaders.filter((l) => l.role_group === 'leader');

        const slots: Array<{
            key: string;
            title: string;
            roleGroup: string;
            people: LineLeaderInfo[];
        }> = [];

        if (mgrs.length > 0) {
            slots.push({
                key: 'mgr',
                title: 'Manager / Chief',
                roleGroup: mgrs[0].role_group,
                people: mgrs,
            });
        }
        slots.push({
            key: 'spv',
            title: 'Supervisor (Spv.)',
            roleGroup: 'spv',
            people: spvs,
        });
        slots.push({
            key: 'as_spv',
            title: 'Asisten Supervisor (As. Spv)',
            roleGroup: 'as_spv',
            people: asSpvs,
        });
        slots.push({
            key: 'adm',
            title: 'Admin Line (ADM)',
            roleGroup: 'adm',
            people: adms,
        });
        if (others.length > 0) {
            slots.push({
                key: 'leader',
                title: 'Leader / Koordinator',
                roleGroup: 'leader',
                people: others,
            });
        }
        return slots;
    }, [profile.leaders]);

    // Member roster search + role filter
    const [memberSearch, setMemberSearch] = useState('');
    const [qcStageFilter, setQcStageFilter] = useState<
        'all' | 'finishing' | 'endline' | 'inline' | 'final_aql'
    >('all');
    const [defectDetailTarget, setDefectDetailTarget] = useState<QcLogRow | null>(null);

    const filteredMembers = useMemo(() => {
        const q = memberSearch.trim().toLowerCase();
        if (!q) return profile.members;
        return profile.members.filter(
            (m) =>
                m.full_name.toLowerCase().includes(q) ||
                m.employee_code.toLowerCase().includes(q) ||
                m.position_name.toLowerCase().includes(q),
        );
    }, [profile.members, memberSearch]);

    const filteredQcLogs = useMemo(() => {
        if (qcStageFilter === 'all') return qcLogs;
        return qcLogs.filter((l) => l.stage === qcStageFilter);
    }, [qcLogs, qcStageFilter]);

    // === Production Output Create / Edit Modal (pre-bound to this line) ===
    const [prodModal, setProdModal] = useState(false);
    const [editingProdId, setEditingProdId] = useState<number | null>(null);
    const [manualMpOverride, setManualMpOverride] = useState(false);
    const [prodStyleManual, setProdStyleManual] = useState(false);
    const [mpSync, setMpSync] = useState<LineManpowerSnapshot | null>(null);
    const [mpLoading, setMpLoading] = useState(false);
    const [prodForm, setProdForm] = useState({
        record_date: TODAY,
        style_code: '',
        target_output: '400',
        actual_output: '400',
        standard_manpower: String(Math.max(1, profile.total_members || 25)),
        actual_manpower: String(Math.max(1, profile.total_members || 25)),
        standard_working_minutes: '480',
        actual_working_minutes: '480',
        rework_qty: '0',
        notes: '',
    });

    function openNewProdModal() {
        const stdMp = Math.max(1, profile.total_members || 25);
        setEditingProdId(null);
        setManualMpOverride(false);
        setProdStyleManual(false);
        setMpSync(null);
        setProdForm({
            record_date: TODAY,
            style_code: '',
            target_output: '400',
            actual_output: '400',
            standard_manpower: String(stdMp),
            actual_manpower: String(stdMp),
            standard_working_minutes: '480',
            actual_working_minutes: '480',
            rework_qty: '0',
            notes: '',
        });
        setProdModal(true);
    }

    function openEditProdModal(row: ProdLogRow) {
        setEditingProdId(row.id);
        setManualMpOverride(false);
        setProdStyleManual(true);
        setMpSync(null);
        setProdForm({
            record_date: row.record_date,
            style_code: row.style_code ?? '',
            target_output: String(row.target_output),
            actual_output: String(row.actual_output),
            standard_manpower: String(row.standard_manpower),
            actual_manpower: String(row.actual_manpower),
            standard_working_minutes: String(row.standard_working_minutes || 480),
            actual_working_minutes: String(row.actual_working_minutes || 480),
            rework_qty: String(row.rework_qty || 0),
            notes: row.notes ?? '',
        });
        setProdModal(true);
    }

    useEffect(() => {
        if (!prodModal || !prodForm.record_date) return;
        const controller = new AbortController();
        setMpLoading(true);
        const qs = new URLSearchParams({
            department_id: String(profile.department_id),
            date: prodForm.record_date,
        });
        fetch(`/production/line-manpower?${qs.toString()}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal,
        })
            .then((r) => (r.ok ? (r.json() as Promise<LineManpowerSnapshot>) : null))
            .then((data) => {
                if (!data) return;
                setMpSync(data);
                setProdForm((prev) => ({
                    ...prev,
                    standard_manpower:
                        editingProdId === null && data.standard_manpower > 0
                            ? String(data.standard_manpower)
                            : prev.standard_manpower,
                    actual_manpower:
                        !manualMpOverride && data.has_attendance_data && data.attended_manpower > 0
                            ? String(data.attended_manpower)
                            : prev.actual_manpower,
                    style_code:
                        editingProdId === null && !prodStyleManual
                            ? (data.line_style_code ?? '')
                            : prev.style_code,
                }));
            })
            .catch(() => {})
            .finally(() => setMpLoading(false));
        return () => controller.abort();
    }, [
        prodModal,
        prodForm.record_date,
        profile.department_id,
        editingProdId,
        manualMpOverride,
        prodStyleManual,
    ]);

    function submitProdOutput(e: FormEvent) {
        e.preventDefault();
        const url = editingProdId
            ? `/production/line-outputs/${editingProdId}`
            : '/production/line-outputs';
        router.post(
            url,
            {
                ...prodForm,
                department_id: profile.department_id,
                production_order_id: null,
                target_output: Number(prodForm.target_output),
                actual_output: Number(prodForm.actual_output),
                standard_manpower: Number(prodForm.standard_manpower),
                actual_manpower: Number(prodForm.actual_manpower),
                manual_manpower_override: manualMpOverride,
                standard_working_minutes: Number(prodForm.standard_working_minutes),
                actual_working_minutes: Number(prodForm.actual_working_minutes),
                rework_qty: Number(prodForm.rework_qty || 0),
            },
            { preserveState: true, preserveScroll: true, onSuccess: () => setProdModal(false) },
        );
    }

    const isMpLockedByHrd =
        Boolean(mpSync?.has_attendance_data && (mpSync?.attended_manpower ?? 0) > 0) &&
        !manualMpOverride;

    // === QC Inspection Create / Edit Modal (pre-bound to this line) ===
    const [qcModal, setQcModal] = useState(false);
    const [editingQcId, setEditingQcId] = useState<number | null>(null);
    const [qcStyleManual, setQcStyleManual] = useState(false);
    const [inlineCtx, setInlineCtx] = useState<QcInlineContext | null>(null);
    const [inlineLoading, setInlineLoading] = useState(false);
    const [inlineEmpSearch, setInlineEmpSearch] = useState('');
    const [inlineContextRev, setInlineContextRev] = useState(0);
    const [inlineSavedBanner, setInlineSavedBanner] = useState<string | null>(null);
    const [qcForm, setQcForm] = useState({
        employee_id: '',
        inspection_date: TODAY,
        stage: 'endline',
        style_code: '',
        inspection_qty: '200',
        defect_qty: '0',
        rework_qty: '0',
        defect_category_id: '',
        notes: '',
    });

    function openNewQcModal() {
        setEditingQcId(null);
        setQcStyleManual(false);
        setInlineEmpSearch('');
        setInlineSavedBanner(null);
        setInlineCtx(null);
        setQcForm({
            employee_id: '',
            inspection_date: TODAY,
            stage: 'endline',
            style_code: '',
            inspection_qty: '200',
            defect_qty: '0',
            rework_qty: '0',
            defect_category_id: '',
            notes: '',
        });
        setQcModal(true);
    }

    function openEditQcModal(row: QcLogRow) {
        setEditingQcId(row.id);
        setQcStyleManual(true);
        setInlineEmpSearch('');
        setInlineSavedBanner(null);
        setInlineCtx(null);
        setQcForm({
            employee_id: row.employee_id ? String(row.employee_id) : '',
            inspection_date: row.inspection_date,
            stage: row.stage || 'endline',
            style_code: row.style_code ?? '',
            inspection_qty: String(row.inspection_qty),
            defect_qty: String(row.defect_qty),
            rework_qty: String(row.rework_qty),
            defect_category_id: row.defect_category_id ? String(row.defect_category_id) : '',
            notes: row.notes ?? '',
        });
        setQcModal(true);
    }

    useEffect(() => {
        if (!qcModal || !qcForm.inspection_date) return;
        const controller = new AbortController();
        setInlineLoading(true);
        const qs = new URLSearchParams({
            department_id: String(profile.department_id),
            date: qcForm.inspection_date,
        });
        fetch(`/qc/inline-context?${qs.toString()}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal,
        })
            .then((r) => (r.ok ? (r.json() as Promise<QcInlineContext>) : null))
            .then((data) => {
                if (!data) return;
                setInlineCtx(data);
                setQcForm((prev) => {
                    const isInlineCreate = prev.stage === 'inline' && editingQcId === null;
                    const nextQty =
                        isInlineCreate && data.line_daily_output > 0
                            ? String(data.line_daily_output)
                            : prev.inspection_qty;
                    const nextStyle =
                        editingQcId === null && !qcStyleManual
                            ? (data.line_style_code ?? '')
                            : prev.style_code;
                    let nextEmpId = prev.employee_id;
                    if (isInlineCreate) {
                        const stillPending = data.pending_employees.some(
                            (emp) => String(emp.id) === prev.employee_id,
                        );
                        if (!stillPending) {
                            nextEmpId = data.pending_employees[0]
                                ? String(data.pending_employees[0].id)
                                : '';
                        }
                    }
                    return {
                        ...prev,
                        inspection_qty: nextQty,
                        style_code: nextStyle,
                        employee_id: nextEmpId,
                    };
                });
            })
            .catch(() => {})
            .finally(() => setInlineLoading(false));
        return () => controller.abort();
    }, [
        qcModal,
        qcForm.inspection_date,
        qcForm.stage,
        profile.department_id,
        editingQcId,
        qcStyleManual,
        inlineContextRev,
    ]);

    const filteredPendingInlineEmps = useMemo(() => {
        const list = inlineCtx?.pending_employees ?? [];
        const q = inlineEmpSearch.trim().toLowerCase();
        if (!q) return list;
        return list.filter(
            (e) =>
                e.full_name.toLowerCase().includes(q) ||
                e.employee_code.toLowerCase().includes(q) ||
                (e.position_name ?? '').toLowerCase().includes(q),
        );
    }, [inlineCtx, inlineEmpSearch]);

    const editingInlineEmp = useMemo(() => {
        if (!editingQcId) return null;
        const found = qcLogs.find((r) => r.id === editingQcId);
        if (!found || !found.employee_id) return null;
        return {
            id: found.employee_id,
            name: found.employee_name ?? `#${found.employee_id}`,
            code: found.employee_code ?? '',
        };
    }, [editingQcId, qcLogs]);

    function submitQcInspection(e: FormEvent, closeAfter = true) {
        e.preventDefault();
        const isInlineCreate = qcForm.stage === 'inline' && editingQcId === null;
        if (isInlineCreate && !qcForm.employee_id) return;
        const savedEmp = inlineCtx?.pending_employees.find(
            (emp) => String(emp.id) === qcForm.employee_id,
        );
        const url = editingQcId ? `/qc/line-inspections/${editingQcId}` : '/qc/line-inspections';
        router.post(
            url,
            {
                department_id: profile.department_id,
                employee_id:
                    qcForm.stage === 'inline' && qcForm.employee_id
                        ? Number(qcForm.employee_id)
                        : null,
                inspection_date: qcForm.inspection_date,
                stage: qcForm.stage,
                production_order_id: null,
                style_code: qcForm.style_code || null,
                inspection_qty: Number(qcForm.inspection_qty),
                defect_qty: Number(qcForm.defect_qty || 0),
                rework_qty: Number(qcForm.rework_qty || 0),
                defect_category_id: qcForm.defect_category_id
                    ? Number(qcForm.defect_category_id)
                    : null,
                notes: qcForm.notes || null,
            },
            {
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    if (closeAfter || !isInlineCreate) {
                        setQcModal(false);
                        setEditingQcId(null);
                    } else {
                        setInlineSavedBanner(
                            savedEmp
                                ? `Tersimpan: ${savedEmp.full_name} (${savedEmp.employee_code}) telah dihapus dari antrean hari ini.`
                                : 'Inspeksi inline tersimpan.',
                        );
                        setQcForm((prev) => ({
                            ...prev,
                            employee_id: '',
                            defect_qty: '0',
                            rework_qty: '0',
                            notes: '',
                        }));
                        setInlineContextRev((v) => v + 1);
                    }
                },
            },
        );
    }

    const tabs: Array<{ key: 'overview' | 'scores' | 'members' | 'cross'; label: string }> = [
        {
            key: 'overview',
            label: isQc
                ? `Performa & Log QC (${qcLogs.length})`
                : `Performa & Log Produksi (${prodLogs.length})`,
        },
        { key: 'scores', label: `Skor Karyawan Line (${board.total})` },
        { key: 'members', label: `Anggota & Absensi (${profile.total_members})` },
        {
            key: 'cross',
            label: isQc
                ? `Log Produksi Line (${prodLogs.length})`
                : `Log QC Line (${qcLogs.length})`,
        },
    ];

    return (
        <div className="min-h-screen bg-[#F6F7F9] text-slate-900">
            <Head
                title={`Profil ${profile.department_name} — ${isQc ? 'QC' : 'Produksi'} — EPMS`}
            />
            <AppHeader active={isQc ? 'qc' : 'production'} />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-5">
                {/* Top Navigation & Line Switcher */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex flex-wrap items-center gap-2.5">
                        <Link
                            href={`${listUrl}?scope=${periodScope}&month=${month}&year=${year}`}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
                        >
                            ← Daftar Line
                        </Link>
                        <select
                            aria-label="Pindah ke Line Lain"
                            value={profile.department_id}
                            onChange={(e) => switchLine(e.target.value)}
                            className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-800"
                        >
                            {prodLines.map((pl) => (
                                <option key={pl.id} value={pl.id}>
                                    {pl.name} ({pl.code} · {pl.active_employees_count} org)
                                </option>
                            ))}
                        </select>
                        {canViewOther && (
                            <div className="inline-flex rounded-lg border border-slate-200 bg-white p-0.5 text-xs">
                                <Link
                                    href={
                                        isQc
                                            ? `${otherUrl}?scope=${periodScope}&month=${month}&year=${year}`
                                            : `${baseUrl}?scope=${periodScope}&month=${month}&year=${year}`
                                    }
                                    className={`rounded-md px-2.5 py-1 font-medium ${
                                        !isQc
                                            ? 'bg-[#1E4D8C] text-white'
                                            : 'text-slate-600 hover:text-slate-900'
                                    }`}
                                >
                                    Produksi
                                </Link>
                                <Link
                                    href={
                                        isQc
                                            ? `${baseUrl}?scope=${periodScope}&month=${month}&year=${year}`
                                            : `${otherUrl}?scope=${periodScope}&month=${month}&year=${year}`
                                    }
                                    className={`rounded-md px-2.5 py-1 font-medium ${
                                        isQc
                                            ? 'bg-[#1E4D8C] text-white'
                                            : 'text-slate-600 hover:text-slate-900'
                                    }`}
                                >
                                    Quality Control
                                </Link>
                            </div>
                        )}
                    </div>

                    {canManage && (
                        <div className="flex flex-wrap gap-2">
                            {!isQc ? (
                                <button
                                    type="button"
                                    onClick={openNewProdModal}
                                    className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                >
                                    + Output Harian {profile.department_name}
                                </button>
                            ) : (
                                <button
                                    type="button"
                                    onClick={openNewQcModal}
                                    className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                >
                                    + Inspeksi QC {profile.department_name}
                                </button>
                            )}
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

                <PeriodFilterBar
                    baseUrl={baseUrl}
                    activeTab={activeTab}
                    periodScope={periodScope}
                    month={month}
                    year={year}
                    availableYears={availableYears}
                    periodLabel={monthLabel}
                    extraParams={activeTab === 'scores' ? { search: filters.search } : {}}
                />

                {/* Profil Line & Struktur Pimpinan */}
                <section className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                    <div className="border-b border-slate-200 bg-gradient-to-r from-[#EEF4FC] via-white to-white px-5 py-4 flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <div className="flex flex-wrap items-center gap-2">
                                <h1 className="text-xl font-bold tracking-[-0.015em] text-slate-900">
                                    {profile.department_name}
                                </h1>
                                <span className="rounded-md border border-[#C7DCF5] bg-white px-2 py-0.5 font-mono text-[11px] font-semibold text-[#1E4D8C]">
                                    {profile.department_code}
                                </span>
                                <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-semibold text-slate-700">
                                    {profile.total_members} Karyawan Aktif
                                </span>
                            </div>
                            <p className="mt-1 text-xs text-slate-600">
                                Status:{' '}
                                <strong className="text-slate-800">
                                    {profile.active_count} Aktif
                                </strong>
                                {profile.probation_count > 0
                                    ? ` · ${profile.probation_count} Probation`
                                    : ''}{' '}
                                | Sistem Upah:{' '}
                                <strong className="text-slate-800">
                                    {profile.contract_count} Kontrak
                                </strong>
                                {profile.all_in_count > 0 ? ` · ${profile.all_in_count} All-In` : ''}
                            </p>
                        </div>

                        <div className="flex flex-wrap gap-1.5 max-w-md justify-end">
                            {profile.position_breakdown.map((pb) => (
                                <span
                                    key={pb.position_name}
                                    className="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-[11px] text-slate-700"
                                >
                                    <strong className="font-mono text-slate-900">{pb.count}</strong>{' '}
                                    {pb.position_name}
                                </span>
                            ))}
                        </div>
                    </div>

                    <div className="p-5">
                        <p className="text-[11px] font-semibold uppercase tracking-wider text-slate-500 mb-3">
                            Struktur Pimpinan &amp; Admin Line
                        </p>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 text-xs">
                            {leadershipSlots.map((slot) => (
                                <div
                                    key={slot.key}
                                    className="rounded-xl border border-slate-200 bg-slate-50/50 p-3.5 space-y-2"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span
                                            className={`rounded-md border px-2 py-0.5 text-[10px] font-semibold ${roleBadgeStyle(
                                                slot.roleGroup,
                                            )}`}
                                        >
                                            {slot.title}
                                        </span>
                                        <span className="font-mono text-[10px] text-slate-400">
                                            {slot.people.length} org
                                        </span>
                                    </div>
                                    {slot.people.length === 0 ? (
                                        <p className="text-[11px] italic text-slate-400 py-1">
                                            Belum ditunjuk pada line ini
                                        </p>
                                    ) : (
                                        <div className="space-y-2">
                                            {slot.people.map((person) => (
                                                <div
                                                    key={person.employee_id}
                                                    className="flex items-center justify-between gap-2 rounded-lg border border-slate-200/80 bg-white px-2.5 py-2"
                                                >
                                                    <div className="min-w-0">
                                                        <p className="font-semibold text-slate-900 truncate">
                                                            {person.full_name}
                                                        </p>
                                                        <p className="text-[10px] text-slate-500 truncate">
                                                            <span className="font-mono">
                                                                {person.employee_code}
                                                            </span>{' '}
                                                            · {person.position_name}
                                                        </p>
                                                    </div>
                                                    <Link
                                                        href={`/employees/${person.employee_id}`}
                                                        className="shrink-0 text-[11px] font-medium text-[#1E4D8C] hover:underline"
                                                    >
                                                        Profil →
                                                    </Link>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                {/* 4-Card KPI Summary Strip */}
                <section className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4 text-xs">
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-1.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-medium text-slate-500">
                                Performa Produksi ({monthLabel})
                            </span>
                            <span className="font-mono text-lg font-bold text-[#1E4D8C]">
                                {prodSummary.total_score ?? '—'}
                            </span>
                        </div>
                        {prodSummary.has_data ? (
                            <>
                                <p className="text-[11px] text-slate-700">
                                    Output:{' '}
                                    <strong className="font-mono">
                                        {prodSummary.total_actual_output.toLocaleString('id-ID')}
                                    </strong>{' '}
                                    / {prodSummary.total_target_output.toLocaleString('id-ID')} pcs
                                    · {prodSummary.working_days_count} hr
                                </p>
                                <p className="text-[10px] font-mono text-slate-500">
                                    Rata MP: {prodSummary.avg_actual_manpower} /{' '}
                                    {prodSummary.avg_standard_manpower} org
                                </p>
                            </>
                        ) : (
                            <p className="text-[11px] text-slate-400">
                                Belum ada catatan output pada periode ini.
                            </p>
                        )}
                    </div>

                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-1.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-medium text-slate-500">
                                Kualitas QC ({monthLabel})
                            </span>
                            <span className="font-mono text-lg font-bold text-emerald-700">
                                {qcSummary.total_score ?? '—'}
                            </span>
                        </div>
                        {qcSummary.has_data ? (
                            <>
                                <p className="text-[11px] text-slate-700">
                                    Diperiksa:{' '}
                                    <strong className="font-mono">
                                        {qcSummary.total_inspected_qty.toLocaleString('id-ID')}
                                    </strong>{' '}
                                    pcs · {qcSummary.inspections_count} log
                                </p>
                                <p className="text-[10px] font-mono text-slate-500">
                                    Defect: {qcSummary.actual_defect_qty.toLocaleString('id-ID')} (
                                    {qcSummary.defect_rate_pct ?? '0'}%) · FPY:{' '}
                                    {qcSummary.fpy_pct ?? '0'}%
                                </p>
                                {((qcSummary.finishing_checked_qty ?? 0) > 0 ||
                                    (qcSummary.endline_checked_qty ?? 0) > 0) && (
                                    <p className="text-[10px] font-mono text-slate-500">
                                        Fin:{' '}
                                        {(qcSummary.finishing_checked_qty ?? 0).toLocaleString(
                                            'id-ID',
                                        )}{' '}
                                        · End:{' '}
                                        {(qcSummary.endline_checked_qty ?? 0).toLocaleString(
                                            'id-ID',
                                        )}
                                        {(qcSummary.endline_finishing_gap_qty ?? 0) !== 0
                                            ? ` · WIP ${(qcSummary.endline_finishing_gap_qty ?? 0) > 0 ? '+' : ''}${(qcSummary.endline_finishing_gap_qty ?? 0).toLocaleString('id-ID')}`
                                            : ''}
                                    </p>
                                )}
                            </>
                        ) : (
                            <p className="text-[11px] text-slate-400">
                                Belum ada inspeksi QC pada periode ini.
                            </p>
                        )}
                    </div>

                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-1.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-medium text-slate-500">
                                Kehadiran Tim Line
                            </span>
                            <span className="font-mono text-lg font-bold text-slate-900">
                                {profile.attendance_summary.attendance_rate_pct
                                    ? `${profile.attendance_summary.attendance_rate_pct}%`
                                    : '—'}
                            </span>
                        </div>
                        {profile.attendance_summary.total_records > 0 ? (
                            <>
                                <p className="text-[11px] text-slate-700">
                                    Hadir{' '}
                                    <strong className="font-mono text-emerald-700">
                                        {profile.attendance_summary.present_count}
                                    </strong>{' '}
                                    · Telat{' '}
                                    <strong className="font-mono text-amber-700">
                                        {profile.attendance_summary.late_count}
                                    </strong>
                                </p>
                                <p className="text-[10px] font-mono text-slate-500">
                                    Sakit/Izin/Cuti: {profile.attendance_summary.excused_count} ·
                                    Alpa:{' '}
                                    <span
                                        className={
                                            profile.attendance_summary.alpha_count > 0
                                                ? 'font-semibold text-red-600'
                                                : ''
                                        }
                                    >
                                        {profile.attendance_summary.alpha_count}
                                    </span>
                                </p>
                            </>
                        ) : (
                            <p className="text-[11px] text-slate-400">
                                Belum ada log absensi pada periode ini.
                            </p>
                        )}
                    </div>

                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-1.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[11px] font-medium text-slate-500">
                                Style Dikerjakan
                            </span>
                            <span className="font-mono text-sm font-bold text-slate-700">
                                {profile.styles_worked.length} style
                            </span>
                        </div>
                        {profile.styles_worked.length === 0 ? (
                            <p className="text-[11px] text-slate-400">
                                Belum ada kode style tercatat pada periode ini.
                            </p>
                        ) : (
                            <div className="flex flex-wrap gap-1.5 pt-0.5">
                                {profile.styles_worked.slice(0, 4).map((st) => (
                                    <span
                                        key={st.style_code}
                                        title={`Produksi: ${st.total_output} pcs (${st.prod_days} hr) | QC: ${st.qc_inspections} log (${st.qc_defects} def)`}
                                        className="rounded border border-[#C7DCF5] bg-[#EEF4FC] px-2 py-0.5 font-mono text-[10px] font-semibold text-[#1E4D8C]"
                                    >
                                        {st.style_code}
                                    </span>
                                ))}
                                {profile.styles_worked.length > 4 && (
                                    <span className="text-[10px] text-slate-500 self-center">
                                        +{profile.styles_worked.length - 4} lainnya
                                    </span>
                                )}
                            </div>
                        )}
                    </div>
                </section>

                {/* Internal Tabs */}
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

                {/* TAB 1: Overview — Indicator Bars + Yearly Monthly Breakdown + Line Logs */}
                {activeTab === 'overview' && (
                    <div className="space-y-4">
                        {/* Sub-indicator Progress Bars */}
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs text-xs space-y-3">
                            <h2 className="font-bold text-slate-900">
                                {isQc
                                    ? `Rincian Indikator Kualitas QC — ${profile.department_name}`
                                    : `Rincian Indikator Performa Produksi — ${profile.department_name}`}
                            </h2>
                            {!isQc ? (
                                <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                                    {[
                                        {
                                            label: 'Pencapaian Target (Bobot 50%)',
                                            score: prodSummary.target_achievement_score,
                                            sub: `${prodSummary.total_actual_output.toLocaleString('id-ID')} / ${prodSummary.total_target_output.toLocaleString('id-ID')} pcs`,
                                        },
                                        {
                                            label: 'Produktivitas Manpower (Bobot 30%)',
                                            score: prodSummary.manpower_productivity_score,
                                            sub: `Rata MP ${prodSummary.avg_actual_manpower} / ${prodSummary.avg_standard_manpower} org`,
                                        },
                                        {
                                            label: 'Konsistensi Target ≥95% (Bobot 20%)',
                                            score: prodSummary.target_consistency_score,
                                            sub: `${prodSummary.consistent_days} dari ${prodSummary.working_days_count} hari`,
                                        },
                                    ].map((item) => (
                                        <div
                                            key={item.label}
                                            className="rounded-lg border border-slate-200/80 bg-slate-50/50 p-3 space-y-1.5"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-medium text-slate-700">
                                                    {item.label}
                                                </span>
                                                <span className="font-mono font-bold text-[#1E4D8C]">
                                                    {item.score ?? '—'}
                                                </span>
                                            </div>
                                            <div className="h-2 w-full rounded-full bg-slate-200 overflow-hidden">
                                                <div
                                                    className="h-full rounded-full bg-[#1E4D8C]"
                                                    style={{ width: pctBarWidth(item.score) }}
                                                />
                                            </div>
                                            <p className="text-[10px] text-slate-500">{item.sub}</p>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                                    {[
                                        {
                                            label: 'Tingkat Defect Aktual (Bobot 50%)',
                                            valueText: qcSummary.defect_rate_pct
                                                ? `${qcSummary.defect_rate_pct}%`
                                                : '—',
                                            barVal: qcSummary.defect_rate_pct
                                                ? String(
                                                      Math.max(
                                                          0,
                                                          100 -
                                                              Number(qcSummary.defect_rate_pct) *
                                                                  12,
                                                      ),
                                                  )
                                                : '0',
                                            sub: `${qcSummary.actual_defect_qty} defect dari ${qcSummary.total_inspected_qty.toLocaleString('id-ID')} pcs`,
                                        },
                                        {
                                            label: 'First Pass Yield / FPY (Bobot 30%)',
                                            valueText: qcSummary.fpy_pct
                                                ? `${qcSummary.fpy_pct}%`
                                                : '—',
                                            barVal: qcSummary.fpy_pct ?? '0',
                                            sub: `Lolos inspeksi pertama`,
                                        },
                                        {
                                            label: 'Tingkat Rework (Bobot 20%)',
                                            valueText: qcSummary.rework_rate_pct
                                                ? `${qcSummary.rework_rate_pct}%`
                                                : '—',
                                            barVal: qcSummary.rework_rate_pct
                                                ? String(
                                                      Math.max(
                                                          0,
                                                          100 -
                                                              Number(qcSummary.rework_rate_pct) *
                                                                  10,
                                                      ),
                                                  )
                                                : '0',
                                            sub: `${qcSummary.actual_rework_qty} pcs rework`,
                                        },
                                    ].map((item) => (
                                        <div
                                            key={item.label}
                                            className="rounded-lg border border-slate-200/80 bg-slate-50/50 p-3 space-y-1.5"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-medium text-slate-700">
                                                    {item.label}
                                                </span>
                                                <span className="font-mono font-bold text-emerald-700">
                                                    {item.valueText}
                                                </span>
                                            </div>
                                            <div className="h-2 w-full rounded-full bg-slate-200 overflow-hidden">
                                                <div
                                                    className="h-full rounded-full bg-emerald-600"
                                                    style={{ width: pctBarWidth(item.barVal) }}
                                                />
                                            </div>
                                            <p className="text-[10px] text-slate-500">{item.sub}</p>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {((qcSummary.finishing_checked_qty ?? 0) > 0 ||
                                (qcSummary.endline_checked_qty ?? 0) > 0) && (
                                <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-3 pt-1">
                                    <div className="rounded-lg border border-emerald-200 bg-emerald-50/60 px-3 py-2">
                                        <p className="text-[10px] font-semibold uppercase tracking-wide text-emerald-800">
                                            QC Finishing (Output Bersih)
                                        </p>
                                        <p className="mt-0.5 font-mono text-sm font-bold text-emerald-950">
                                            {(qcSummary.finishing_checked_qty ?? 0).toLocaleString(
                                                'id-ID',
                                            )}{' '}
                                            pcs
                                        </p>
                                        <p className="text-[10px] font-mono text-emerald-700">
                                            Defect:{' '}
                                            {(qcSummary.finishing_defect_qty ?? 0).toLocaleString(
                                                'id-ID',
                                            )}{' '}
                                            pcs ({qcSummary.finishing_defect_pct ?? '0.00'}%)
                                        </p>
                                    </div>
                                    <div className="rounded-lg border border-indigo-200 bg-indigo-50/60 px-3 py-2">
                                        <p className="text-[10px] font-semibold uppercase tracking-wide text-indigo-800">
                                            QC Endline (Akhir Line)
                                        </p>
                                        <p className="mt-0.5 font-mono text-sm font-bold text-indigo-950">
                                            {(qcSummary.endline_checked_qty ?? 0).toLocaleString(
                                                'id-ID',
                                            )}{' '}
                                            pcs
                                        </p>
                                        <p className="text-[10px] font-mono text-indigo-700">
                                            Defect:{' '}
                                            {(qcSummary.endline_defect_qty ?? 0).toLocaleString(
                                                'id-ID',
                                            )}{' '}
                                            pcs ({qcSummary.endline_defect_pct ?? '0.00'}%)
                                        </p>
                                    </div>
                                    <div className="rounded-lg border border-amber-200 bg-amber-50/60 px-3 py-2">
                                        <div className="flex items-center gap-1.5">
                                            <p className="text-[10px] font-semibold uppercase tracking-wide text-amber-800">
                                                Selisih Endline – Finishing
                                            </p>
                                            <InfoTooltip text="Barang yang sudah dicek QC Endline namun masih dalam proses ironing atau belum masuk cek QC Finishing." />
                                        </div>
                                        <p className="mt-0.5 font-mono text-sm font-bold text-amber-950">
                                            {(qcSummary.endline_finishing_gap_qty ?? 0) > 0
                                                ? '+'
                                                : ''}
                                            {(
                                                qcSummary.endline_finishing_gap_qty ?? 0
                                            ).toLocaleString('id-ID')}{' '}
                                            pcs
                                        </p>
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* Monthly Breakdown Table when viewing Tahunan */}
                        {periodScope === 'yearly' && profile.monthly_trend.length > 0 && (
                            <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                                <div className="border-b border-slate-200 bg-slate-50 px-4 py-2.5 flex items-center justify-between">
                                    <h3 className="text-xs font-bold text-slate-800">
                                        Rekap Per Bulan — Tahun {year} (Klik bulan untuk detail
                                        bulanan)
                                    </h3>
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-b border-slate-200 bg-slate-50/60 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-4 py-2">Bulan</th>
                                                <th className="px-4 py-2">Hari Produksi</th>
                                                <th className="px-4 py-2">Output / Target</th>
                                                <th className="px-4 py-2">Capai %</th>
                                                <th className="px-4 py-2">Inspeksi QC</th>
                                                <th className="px-4 py-2">Defect / FPY</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {profile.monthly_trend.map((m) => (
                                                <tr
                                                    key={m.ym}
                                                    onClick={() =>
                                                        router.get(
                                                            baseUrl,
                                                            {
                                                                scope: 'monthly',
                                                                month: m.ym,
                                                                year,
                                                                tab: activeTab,
                                                            },
                                                            {
                                                                preserveState: true,
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                    className={`cursor-pointer hover:bg-[#EEF4FC]/50 ${
                                                        m.prod_days > 0 || m.qc_inspections > 0
                                                            ? 'bg-white'
                                                            : 'text-slate-400'
                                                    }`}
                                                >
                                                    <td className="px-4 py-2 font-semibold text-[#1E4D8C]">
                                                        {m.month_label} {year}
                                                    </td>
                                                    <td className="px-4 py-2 font-mono">
                                                        {m.prod_days} hr
                                                    </td>
                                                    <td className="px-4 py-2 font-mono">
                                                        {m.actual_output.toLocaleString('id-ID')} /{' '}
                                                        {m.target_output.toLocaleString('id-ID')}
                                                    </td>
                                                    <td className="px-4 py-2 font-mono">
                                                        {m.target_pct ? `${m.target_pct}%` : '—'}
                                                    </td>
                                                    <td className="px-4 py-2 font-mono">
                                                        {m.qc_inspections} log (
                                                        {m.qc_inspected_qty.toLocaleString('id-ID')}{' '}
                                                        pcs)
                                                    </td>
                                                    <td className="px-4 py-2 font-mono">
                                                        {m.qc_inspections > 0
                                                            ? `${m.qc_defect_qty} def · FPY ${m.qc_fpy_pct ?? '0'}%`
                                                            : '—'}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}

                        {/* Dedicated Per-Line Log Table (Primary Module) */}
                        {!isQc ? (
                            <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                                <div className="border-b border-slate-200 bg-slate-50 px-4 py-3 flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <h3 className="text-xs font-bold text-slate-900">
                                            Log Output Harian — {profile.department_name}
                                        </h3>
                                        <p className="text-[11px] text-slate-500">
                                            Khusus line ini pada periode {monthLabel} (
                                            {prodLogs.length} catatan).
                                        </p>
                                    </div>
                                    {canManage && (
                                        <button
                                            type="button"
                                            onClick={openNewProdModal}
                                            className="rounded-lg bg-[#1E4D8C] px-3 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                        >
                                            + Catat Output
                                        </button>
                                    )}
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-b border-slate-200 bg-slate-50/70 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-4 py-2.5">Tanggal</th>
                                                <th className="px-4 py-2.5">Aktual / Target</th>
                                                <th className="px-4 py-2.5">MP Hadir / Std</th>
                                                <th className="px-4 py-2.5">Style</th>
                                                <th className="px-4 py-2.5">Catatan</th>
                                                {canManage && (
                                                    <th className="px-4 py-2.5 text-right">Aksi</th>
                                                )}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {prodLogs.length === 0 ? (
                                                <tr>
                                                    <td
                                                        colSpan={canManage ? 6 : 5}
                                                        className="px-4 py-8 text-center text-slate-400"
                                                    >
                                                        Belum ada catatan output harian untuk{' '}
                                                        {profile.department_name} pada {monthLabel}.
                                                    </td>
                                                </tr>
                                            ) : (
                                                prodLogs.map((l) => (
                                                    <tr key={l.id} className="hover:bg-slate-50/70">
                                                        <td className="px-4 py-2.5 font-mono whitespace-nowrap">
                                                            {formatDateId(l.record_date)}
                                                        </td>
                                                        <td className="px-4 py-2.5 font-mono">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <span>
                                                                    <strong>
                                                                        {l.actual_output.toLocaleString(
                                                                            'id-ID',
                                                                        )}
                                                                    </strong>{' '}
                                                                    /{' '}
                                                                    {l.target_output.toLocaleString(
                                                                        'id-ID',
                                                                    )}{' '}
                                                                    pcs
                                                                </span>
                                                                {l.output_source ===
                                                                    'qc_finishing' && (
                                                                    <span className="rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 font-sans text-[10px] font-semibold text-emerald-800">
                                                                        QC Finishing
                                                                    </span>
                                                                )}
                                                            </div>
                                                            {l.target_per_slot && l.time_slots ? (
                                                                <p className="text-[10px] text-slate-500">
                                                                    Target: {l.target_per_slot} ×{' '}
                                                                    {l.time_slots} slot
                                                                </p>
                                                            ) : null}
                                                        </td>
                                                        <td className="px-4 py-2.5 font-mono">
                                                            {l.actual_manpower} /{' '}
                                                            {l.standard_manpower} org
                                                        </td>
                                                        <td className="px-4 py-2.5 font-mono">
                                                            {l.style_code ? (
                                                                <span className="rounded bg-[#EEF4FC] px-2 py-0.5 text-[#1E4D8C] font-semibold">
                                                                    {l.style_code}
                                                                </span>
                                                            ) : (
                                                                <span className="text-slate-400">
                                                                    —
                                                                </span>
                                                            )}
                                                        </td>
                                                        <td className="px-4 py-2.5 text-slate-600 max-w-xs truncate">
                                                            {l.notes || '—'}
                                                        </td>
                                                        {canManage && (
                                                            <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        openEditProdModal(l)
                                                                    }
                                                                    className="rounded border border-slate-300 bg-white px-2.5 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                                                >
                                                                    Edit / Style
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setDeleteTarget({
                                                                            url: `/production/line-outputs/${l.id}/delete`,
                                                                            title: 'Hapus Output Harian Line',
                                                                            description: `Hapus data output ${profile.department_name} tanggal ${formatDateId(l.record_date)} (${l.actual_output}/${l.target_output} pcs${l.style_code ? `, Style ${l.style_code}` : ''})?`,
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
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        ) : (
                            <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                                <div className="border-b border-slate-200 bg-slate-50 px-4 py-3 flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <h3 className="text-xs font-bold text-slate-900">
                                            Log Inspeksi QC — {profile.department_name}
                                        </h3>
                                        <p className="text-[11px] text-slate-500">
                                            Khusus line ini pada periode {monthLabel} (
                                            {filteredQcLogs.length} catatan).
                                        </p>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {(
                                            [
                                                ['all', 'Semua Tahap'],
                                                ['finishing', 'QC Finishing'],
                                                ['endline', 'QC Endline'],
                                                ['inline', 'QC Inline'],
                                                ['final_aql', 'Final AQL'],
                                            ] as const
                                        ).map(([k, lbl]) => (
                                            <button
                                                key={k}
                                                type="button"
                                                onClick={() => setQcStageFilter(k)}
                                                className={`rounded-md px-2.5 py-1 text-[11px] font-medium border cursor-pointer ${
                                                    qcStageFilter === k
                                                        ? 'border-[#1E4D8C] bg-[#EEF4FC] text-[#1E4D8C]'
                                                        : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                                                }`}
                                            >
                                                {lbl}
                                            </button>
                                        ))}
                                        {canManage && (
                                            <button
                                                type="button"
                                                onClick={openNewQcModal}
                                                className="ml-1 rounded-lg bg-[#1E4D8C] px-3 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                            >
                                                + Inspeksi QC
                                            </button>
                                        )}
                                    </div>
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-b border-slate-200 bg-slate-50/70 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-4 py-2.5">Tanggal</th>
                                                <th className="px-4 py-2.5">Tahap / Karyawan</th>
                                                <th className="px-4 py-2.5">Diperiksa</th>
                                                <th className="px-4 py-2.5">Defect / Rework</th>
                                                <th className="px-4 py-2.5">Style / Kategori</th>
                                                {canManage && (
                                                    <th className="px-4 py-2.5 text-right">Aksi</th>
                                                )}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {filteredQcLogs.length === 0 ? (
                                                <tr>
                                                    <td
                                                        colSpan={canManage ? 6 : 5}
                                                        className="px-4 py-8 text-center text-slate-400"
                                                    >
                                                        Belum ada catatan inspeksi QC untuk{' '}
                                                        {profile.department_name} pada {monthLabel}.
                                                    </td>
                                                </tr>
                                            ) : (
                                                filteredQcLogs.map((l) => {
                                                    const stBadge = qcStageBadge(l.stage);
                                                    const breakdown = Array.isArray(
                                                        l.defect_breakdown_json,
                                                    )
                                                        ? l.defect_breakdown_json
                                                        : [];
                                                    const defPct =
                                                        l.inspection_qty > 0
                                                            ? (
                                                                  (l.defect_qty /
                                                                      l.inspection_qty) *
                                                                  100
                                                              ).toFixed(2)
                                                            : '0.00';
                                                    return (
                                                    <tr key={l.id} className="hover:bg-slate-50/70">
                                                        <td className="px-4 py-2.5 font-mono whitespace-nowrap">
                                                            {formatDateId(l.inspection_date)}
                                                        </td>
                                                        <td className="px-4 py-2.5">
                                                            <span
                                                                className={`inline-block rounded-md border px-2 py-0.5 text-[10px] font-semibold ${stBadge.cls}`}
                                                            >
                                                                {stBadge.label}
                                                            </span>
                                                            {l.employee_name && (
                                                                <p className="mt-0.5 text-[11px] font-medium text-[#1E4D8C]">
                                                                    {l.employee_name}
                                                                    {l.employee_code
                                                                        ? ` (${l.employee_code})`
                                                                        : ''}
                                                                </p>
                                                            )}
                                                        </td>
                                                        <td className="px-4 py-2.5 font-mono">
                                                            {l.inspection_qty.toLocaleString(
                                                                'id-ID',
                                                            )}
                                                        </td>
                                                        <td className="px-4 py-2.5 font-mono">
                                                            <div>
                                                                <strong>{l.defect_qty}</strong> def (
                                                                {defPct}%) · {l.rework_qty} rwk
                                                            </div>
                                                            {breakdown.length > 0 && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setDefectDetailTarget(l)
                                                                    }
                                                                    className="mt-1 inline-flex items-center rounded border border-[#C7DCF5] bg-[#EEF4FC] px-2 py-0.5 font-sans text-[10px] font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                                                                >
                                                                    Detail Defect ({breakdown.length})
                                                                </button>
                                                            )}
                                                        </td>
                                                        <td className="px-4 py-2.5 text-slate-600">
                                                            {l.style_code ? (
                                                                <span className="rounded bg-[#EEF4FC] px-2 py-0.5 font-mono font-semibold text-[#1E4D8C]">
                                                                    {l.style_code}
                                                                </span>
                                                            ) : (
                                                                <span className="text-slate-400">
                                                                    —
                                                                </span>
                                                            )}
                                                            {l.defect_category_name
                                                                ? ` · ${l.defect_category_name}`
                                                                : ''}
                                                        </td>
                                                        {canManage && (
                                                            <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        openEditQcModal(l)
                                                                    }
                                                                    className="rounded border border-slate-300 bg-white px-2.5 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                                                >
                                                                    Edit / Style
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setDeleteTarget({
                                                                            url: `/qc/line-inspections/${l.id}/delete`,
                                                                            title: 'Hapus Inspeksi QC Line',
                                                                            description: `Hapus inspeksi QC ${l.stage}${l.employee_name ? ` (${l.employee_name})` : ''} pada ${profile.department_name} tanggal ${formatDateId(l.inspection_date)}?`,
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
                                                    );
                                                })
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}
                    </div>
                )}

                {/* TAB 2: Employee Scoreboard Scoped to This Line */}
                {activeTab === 'scores' && (
                    <OpScoreBoard
                        baseUrl={baseUrl}
                        month={month}
                        monthLabel={monthLabel}
                        periodScope={periodScope}
                        year={year}
                        hidePeriodFilter
                        hideDepartmentFilter
                        activeTab="scores"
                        search={filters.search}
                        departmentId={profile.department_id}
                        departments={[]}
                        board={board}
                    />
                )}

                {/* TAB 3: Full Line Member Roster & Attendance */}
                {activeTab === 'members' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                        <div className="border-b border-slate-200 bg-slate-50 px-4 py-3 flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 className="text-xs font-bold text-slate-900">
                                    Daftar Anggota — {profile.department_name}
                                </h3>
                                <p className="text-[11px] text-slate-500">
                                    Seluruh pimpinan, admin, dan operator aktif beserta rekap
                                    absensi {monthLabel}.
                                </p>
                            </div>
                            <input
                                type="text"
                                value={memberSearch}
                                onChange={(e) => setMemberSearch(e.target.value)}
                                placeholder="Cari nama, NIK, atau jabatan..."
                                className="w-full sm:w-64 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                            />
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-slate-200 bg-slate-50/70 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-4 py-2.5">Karyawan</th>
                                        <th className="px-4 py-2.5">Jabatan</th>
                                        <th className="px-4 py-2.5">Sistem Upah / Masuk</th>
                                        <th className="px-4 py-2.5">Absensi ({monthLabel})</th>
                                        <th className="px-4 py-2.5">QC Inline / SP</th>
                                        <th className="px-4 py-2.5 text-right">Profil</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {filteredMembers.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={6}
                                                className="px-4 py-8 text-center text-slate-400"
                                            >
                                                Tidak ada anggota line yang cocok dengan pencarian.
                                            </td>
                                        </tr>
                                    ) : (
                                        filteredMembers.map((m) => (
                                            <tr key={m.id} className="hover:bg-slate-50/70">
                                                <td className="px-4 py-2.5">
                                                    <p className="font-semibold text-slate-900">
                                                        {m.full_name}
                                                    </p>
                                                    <p className="font-mono text-[10px] text-slate-500">
                                                        {m.employee_code}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <span
                                                        className={`inline-block rounded-md border px-2 py-0.5 text-[11px] font-medium ${roleBadgeStyle(
                                                            m.role_group,
                                                        )}`}
                                                    >
                                                        {m.position_name}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-2.5 text-[11px] text-slate-600">
                                                    <span className="font-medium text-slate-800">
                                                        {m.duty_kind === 'all_in'
                                                            ? 'All-In'
                                                            : 'Kontrak'}
                                                    </span>
                                                    <p className="font-mono text-[10px] text-slate-500">
                                                        Masuk: {formatDateId(m.join_date)}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-2.5 font-mono text-[11px]">
                                                    <span className="text-emerald-700 font-semibold">
                                                        {m.present_days}H
                                                    </span>{' '}
                                                    ·{' '}
                                                    <span className="text-amber-700">
                                                        {m.late_days}T
                                                    </span>{' '}
                                                    ·{' '}
                                                    <span className="text-slate-600">
                                                        {m.excused_days}I
                                                    </span>{' '}
                                                    ·{' '}
                                                    <span
                                                        className={
                                                            m.alpha_days > 0
                                                                ? 'text-red-600 font-semibold'
                                                                : 'text-slate-400'
                                                        }
                                                    >
                                                        {m.alpha_days}A
                                                    </span>
                                                </td>
                                                <td className="px-4 py-2.5 font-mono text-[11px]">
                                                    <span>{m.inline_qc_count} QC</span>
                                                    {m.sp_count > 0 && (
                                                        <span className="ml-1.5 rounded bg-red-50 px-1.5 py-0.5 text-[10px] font-semibold text-red-700">
                                                            {m.sp_count} SP
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-2.5 text-right">
                                                    <Link
                                                        href={`/employees/${m.id}`}
                                                        className="rounded border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-[#1E4D8C] hover:bg-[#EEF4FC]"
                                                    >
                                                        Lihat Profil →
                                                    </Link>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {/* TAB 4: Cross-Module View (QC logs inside Production Line Profile, or Production logs inside QC Line Profile) */}
                {activeTab === 'cross' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                        <div className="border-b border-slate-200 bg-slate-50 px-4 py-3 flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h3 className="text-xs font-bold text-slate-900">
                                    {isQc
                                        ? `Data Output Produksi — ${profile.department_name}`
                                        : `Data Inspeksi QC — ${profile.department_name}`}
                                </h3>
                                <p className="text-[11px] text-slate-500">
                                    Tampilan lintas modul untuk sinkronisasi target, output, dan
                                    kualitas pada periode {monthLabel}.
                                </p>
                            </div>
                            {canViewOther && (
                                <Link
                                    href={`${otherUrl}?scope=${periodScope}&month=${month}&year=${year}`}
                                    className="rounded-lg border border-[#1E4D8C] bg-[#EEF4FC] px-3 py-1.5 text-xs font-semibold text-[#1E4D8C] hover:bg-[#dfeafa]"
                                >
                                    Buka Mode {isQc ? 'Produksi' : 'QC'} Line Ini →
                                </Link>
                            )}
                        </div>
                        <div className="overflow-x-auto">
                            {isQc ? (
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-slate-200 bg-slate-50/70 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-2.5">Tanggal</th>
                                            <th className="px-4 py-2.5">Aktual / Target</th>
                                            <th className="px-4 py-2.5">MP Hadir / Std</th>
                                            <th className="px-4 py-2.5">Style</th>
                                            <th className="px-4 py-2.5">Catatan</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {prodLogs.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={5}
                                                    className="px-4 py-8 text-center text-slate-400"
                                                >
                                                    Belum ada log output produksi pada periode ini.
                                                </td>
                                            </tr>
                                        ) : (
                                            prodLogs.map((l) => (
                                                <tr key={l.id}>
                                                    <td className="px-4 py-2.5 font-mono">
                                                        {formatDateId(l.record_date)}
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <span>
                                                                {l.actual_output.toLocaleString(
                                                                    'id-ID',
                                                                )}{' '}
                                                                /{' '}
                                                                {l.target_output.toLocaleString(
                                                                    'id-ID',
                                                                )}{' '}
                                                                pcs
                                                            </span>
                                                            {l.output_source === 'qc_finishing' && (
                                                                <span className="rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 font-sans text-[10px] font-semibold text-emerald-800">
                                                                    QC Finishing
                                                                </span>
                                                            )}
                                                        </div>
                                                        {l.target_per_slot && l.time_slots ? (
                                                            <p className="text-[10px] text-slate-500">
                                                                Target: {l.target_per_slot} ×{' '}
                                                                {l.time_slots} slot
                                                            </p>
                                                        ) : null}
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono">
                                                        {l.actual_manpower} / {l.standard_manpower}{' '}
                                                        org
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono">
                                                        {l.style_code ?? '—'}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-slate-600">
                                                        {l.notes || '—'}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            ) : (
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-slate-200 bg-slate-50/70 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-2.5">Tanggal</th>
                                            <th className="px-4 py-2.5">Stage / Karyawan</th>
                                            <th className="px-4 py-2.5">Diperiksa</th>
                                            <th className="px-4 py-2.5">Defect / Rework</th>
                                            <th className="px-4 py-2.5">Style / Kategori</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {qcLogs.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={5}
                                                    className="px-4 py-8 text-center text-slate-400"
                                                >
                                                    Belum ada log inspeksi QC pada periode ini.
                                                </td>
                                            </tr>
                                        ) : (
                                            qcLogs.map((l) => {
                                                const stBadge = qcStageBadge(l.stage);
                                                const breakdown = Array.isArray(
                                                    l.defect_breakdown_json,
                                                )
                                                    ? l.defect_breakdown_json
                                                    : [];
                                                const defPct =
                                                    l.inspection_qty > 0
                                                        ? (
                                                              (l.defect_qty / l.inspection_qty) *
                                                              100
                                                          ).toFixed(2)
                                                        : '0.00';
                                                return (
                                                <tr key={l.id}>
                                                    <td className="px-4 py-2.5 font-mono">
                                                        {formatDateId(l.inspection_date)}
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <span
                                                            className={`inline-block rounded-md border px-2 py-0.5 text-[10px] font-semibold ${stBadge.cls}`}
                                                        >
                                                            {stBadge.label}
                                                        </span>
                                                        {l.employee_name
                                                            ? ` · ${l.employee_name}`
                                                            : ''}
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono">
                                                        {l.inspection_qty.toLocaleString('id-ID')}
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono">
                                                        <div>
                                                            {l.defect_qty} def ({defPct}%) /{' '}
                                                            {l.rework_qty} rwk
                                                        </div>
                                                        {breakdown.length > 0 && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setDefectDetailTarget(l)
                                                                }
                                                                className="mt-1 inline-flex items-center rounded border border-[#C7DCF5] bg-[#EEF4FC] px-2 py-0.5 font-sans text-[10px] font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                                                            >
                                                                Detail Defect ({breakdown.length})
                                                            </button>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono">
                                                        {l.style_code ?? '—'}
                                                        {l.defect_category_name
                                                            ? ` · ${l.defect_category_name}`
                                                            : ''}
                                                    </td>
                                                </tr>
                                                );
                                            })
                                        )}
                                    </tbody>
                                </table>
                            )}
                        </div>
                    </div>
                )}
            </main>

            {/* Production Modal (pre-locked to this line) */}
            <Modal
                open={prodModal}
                onClose={() => setProdModal(false)}
                size="lg"
                title={
                    editingProdId
                        ? `Edit Output & Style — ${profile.department_name}`
                        : `Catat Output Harian — ${profile.department_name}`
                }
                subtitle="Manpower hadir disinkronkan otomatis dari absensi HRD dan Style tersinkron dua arah dengan QC."
            >
                <form onSubmit={submitProdOutput} className="space-y-4 text-xs">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Line / Departemen</label>
                            <div className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 font-semibold text-slate-800">
                                {profile.department_name} ({profile.department_code} ·{' '}
                                {profile.total_members} org)
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Tanggal *{' '}
                                <span className="text-[10px] font-normal text-slate-500">
                                    (dd/mm/yyyy)
                                </span>
                            </label>
                            <DateInputDdMmYyyy
                                required
                                value={prodForm.record_date}
                                onChange={(isoDate) => {
                                    if (editingProdId === null) setProdStyleManual(false);
                                    setProdForm((prev) => ({ ...prev, record_date: isoDate }));
                                }}
                            />
                        </div>
                    </div>

                    <div
                        className={`rounded-lg border px-3.5 py-2.5 ${
                            mpSync?.has_attendance_data && mpSync.attended_manpower > 0
                                ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900'
                                : 'border-amber-200 bg-amber-50/70 text-amber-900'
                        }`}
                    >
                        {mpLoading ? (
                            <span>Menyinkronkan manpower hadir dari absensi HRD...</span>
                        ) : mpSync?.has_attendance_data && mpSync.attended_manpower > 0 ? (
                            <div className="space-y-1.5">
                                <p>
                                    <strong>Sinkron HRD:</strong>{' '}
                                    <strong className="font-mono">{mpSync.attended_manpower}</strong>{' '}
                                    hadir ({mpSync.present_count} tepat waktu, {mpSync.late_count}{' '}
                                    telat) dari{' '}
                                    <strong className="font-mono">{mpSync.standard_manpower}</strong>{' '}
                                    aktif.
                                </p>
                                <label className="inline-flex items-center gap-2 text-[11px] cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={manualMpOverride}
                                        onChange={(e) => setManualMpOverride(e.target.checked)}
                                    />
                                    <span>Koreksi manual manpower (operator bantuan lintas line)</span>
                                </label>
                            </div>
                        ) : (
                            <span>
                                Absensi HRD tanggal ini belum masuk (aktif:{' '}
                                <strong className="font-mono">
                                    {mpSync?.standard_manpower ?? profile.total_members}
                                </strong>{' '}
                                org).
                            </span>
                        )}
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">
                                Target Output Line (pcs) *
                            </label>
                            <input
                                type="number"
                                required
                                min={1}
                                value={prodForm.target_output}
                                onChange={(e) =>
                                    setProdForm({ ...prodForm, target_output: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Output Aktual Line (pcs) *
                            </label>
                            <input
                                type="number"
                                required
                                min={0}
                                value={prodForm.actual_output}
                                onChange={(e) =>
                                    setProdForm({ ...prodForm, actual_output: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Manpower Standar (org) *</label>
                            <input
                                type="number"
                                required
                                min={1}
                                value={prodForm.standard_manpower}
                                onChange={(e) =>
                                    setProdForm({ ...prodForm, standard_manpower: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Manpower Hadir Aktual (org) *
                            </label>
                            <input
                                type="number"
                                required
                                min={1}
                                readOnly={isMpLockedByHrd}
                                value={prodForm.actual_manpower}
                                onChange={(e) =>
                                    setProdForm({ ...prodForm, actual_manpower: e.target.value })
                                }
                                className={`w-full rounded-lg border px-3 py-1.5 font-mono ${
                                    isMpLockedByHrd
                                        ? 'border-emerald-300 bg-emerald-50/50 text-emerald-900'
                                        : 'border-slate-300 bg-white'
                                }`}
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <StyleDropdown
                            value={prodForm.style_code}
                            onChange={(nextStyle) => {
                                setProdStyleManual(true);
                                setProdForm((prev) => ({ ...prev, style_code: nextStyle }));
                            }}
                            styles={styles}
                            syncedStyle={mpSync?.line_style_code}
                            syncSource={mpSync?.line_style_source}
                            currentModule="production"
                            label="Kode Style / Model"
                        />
                        <div>
                            <label className="block font-medium mb-1">Catatan Operasional</label>
                            <input
                                type="text"
                                value={prodForm.notes}
                                onChange={(e) =>
                                    setProdForm({ ...prodForm, notes: e.target.value })
                                }
                                placeholder="Opsional"
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setProdModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            {editingProdId ? 'Simpan Perubahan' : 'Simpan Output Line'}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* QC Modal (pre-locked to this line) */}
            <Modal
                open={qcModal}
                onClose={() => {
                    setQcModal(false);
                    setEditingQcId(null);
                    setInlineSavedBanner(null);
                }}
                size="lg"
                title={
                    editingQcId
                        ? `Edit Inspeksi QC — ${profile.department_name}`
                        : `Catat Inspeksi QC — ${profile.department_name}`
                }
                subtitle="Style tersinkron dua arah dengan Produksi; tahap Inline otomatis memuat daftar karyawan line yang belum diperiksa hari ini."
            >
                <form
                    onSubmit={(e) =>
                        submitQcInspection(e, !(qcForm.stage === 'inline' && !editingQcId))
                    }
                    className="space-y-4 text-xs"
                >
                    {inlineSavedBanner && (
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 font-medium text-emerald-900">
                            {inlineSavedBanner}
                        </div>
                    )}

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Line / Departemen</label>
                            <div className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 font-semibold text-slate-800">
                                {profile.department_name} ({profile.department_code} ·{' '}
                                {profile.total_members} org)
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Tanggal Inspeksi *{' '}
                                <span className="text-[10px] font-normal text-slate-500">
                                    (dd/mm/yyyy)
                                </span>
                            </label>
                            <DateInputDdMmYyyy
                                required
                                value={qcForm.inspection_date}
                                onChange={(isoDate) => {
                                    setInlineSavedBanner(null);
                                    if (editingQcId === null) setQcStyleManual(false);
                                    setQcForm((prev) => ({
                                        ...prev,
                                        inspection_date: isoDate,
                                        employee_id: '',
                                    }));
                                }}
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Tahap Inspeksi QC *</label>
                            <select
                                value={qcForm.stage}
                                onChange={(e) => setQcForm({ ...qcForm, stage: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="finishing">QC Finishing (Output Bersih — Per Line)</option>
                                <option value="endline">Endline (Akhir Line — Per Line)</option>
                                <option value="inline">Inline (Proses Line — Per Karyawan)</option>
                                <option value="final_aql">Final / AQL</option>
                            </select>
                        </div>
                        <StyleDropdown
                            value={qcForm.style_code}
                            onChange={(nextStyle) => {
                                setQcStyleManual(true);
                                setQcForm((prev) => ({ ...prev, style_code: nextStyle }));
                            }}
                            styles={styles}
                            syncedStyle={inlineCtx?.line_style_code}
                            syncSource={inlineCtx?.line_style_source}
                            currentModule="qc"
                            label="Kode Style"
                        />
                    </div>

                    {qcForm.stage === 'inline' && (
                        <div className="rounded-xl border border-[#C7DCF5] bg-[#EEF4FC]/45 p-3.5 space-y-2.5">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="font-bold text-[#1E4D8C]">
                                    Karyawan Line — Inspeksi Inline Per Orang
                                </p>
                                {inlineCtx && (
                                    <span className="rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 font-mono text-[10px] font-semibold text-emerald-800">
                                        {inlineCtx.line_daily_output > 0
                                            ? `Output Line: ${inlineCtx.line_daily_output} pcs`
                                            : 'Output belum diisi'}
                                    </span>
                                )}
                            </div>
                            {editingQcId && editingInlineEmp ? (
                                <div className="rounded-lg border border-slate-200 bg-white px-3 py-2">
                                    <strong>{editingInlineEmp.name}</strong> ({editingInlineEmp.code}
                                    )
                                </div>
                            ) : (
                                <>
                                    <input
                                        type="text"
                                        value={inlineEmpSearch}
                                        onChange={(e) => setInlineEmpSearch(e.target.value)}
                                        placeholder="Cari nama atau NIK karyawan line..."
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5"
                                    />
                                    {inlineLoading ? (
                                        <p className="text-slate-500">Memuat daftar karyawan...</p>
                                    ) : (
                                        <div className="max-h-40 overflow-y-auto rounded-lg border border-slate-200 bg-white divide-y divide-slate-100">
                                            {filteredPendingInlineEmps.map((emp) => {
                                                const sel = String(emp.id) === qcForm.employee_id;
                                                return (
                                                    <button
                                                        key={emp.id}
                                                        type="button"
                                                        onClick={() =>
                                                            setQcForm({
                                                                ...qcForm,
                                                                employee_id: String(emp.id),
                                                            })
                                                        }
                                                        className={`w-full px-3 py-2 text-left flex items-center justify-between cursor-pointer ${
                                                            sel
                                                                ? 'bg-[#EEF4FC] text-[#163C72]'
                                                                : 'hover:bg-slate-50'
                                                        }`}
                                                    >
                                                        <span>
                                                            <strong>{emp.full_name}</strong>{' '}
                                                            <span className="font-mono text-[10px] text-slate-500">
                                                                ({emp.employee_code})
                                                            </span>
                                                        </span>
                                                        {emp.attendance_status && (
                                                            <span
                                                                className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${statusBadgeClass(
                                                                    emp.attendance_status,
                                                                )}`}
                                                            >
                                                                {statusLabelId(emp.attendance_status)}
                                                            </span>
                                                        )}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    )}
                                </>
                            )}
                        </div>
                    )}

                    <div>
                        <label className="block font-medium mb-1">
                            Kategori Defect Dominan (Opsional)
                        </label>
                        <select
                            value={qcForm.defect_category_id}
                            onChange={(e) =>
                                setQcForm({ ...qcForm, defect_category_id: e.target.value })
                            }
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                        >
                            <option value="">-- Nihil / Tidak ditentukan --</option>
                            {defectCategories.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.code} — {c.name} ({c.severity})
                                </option>
                            ))}
                        </select>
                    </div>

                    <div className="grid grid-cols-3 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Qty Diperiksa *</label>
                            <input
                                type="number"
                                required
                                min={1}
                                value={qcForm.inspection_qty}
                                onChange={(e) =>
                                    setQcForm({ ...qcForm, inspection_qty: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Qty Defect *</label>
                            <input
                                type="number"
                                required
                                min={0}
                                value={qcForm.defect_qty}
                                onChange={(e) =>
                                    setQcForm({ ...qcForm, defect_qty: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Qty Rework *</label>
                            <input
                                type="number"
                                required
                                min={0}
                                value={qcForm.rework_qty}
                                onChange={(e) =>
                                    setQcForm({ ...qcForm, rework_qty: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => {
                                setQcModal(false);
                                setEditingQcId(null);
                            }}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        {qcForm.stage === 'inline' && !editingQcId ? (
                            <>
                                <button
                                    type="submit"
                                    disabled={!qcForm.employee_id}
                                    className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                                >
                                    Simpan &amp; Lanjut Berikutnya
                                </button>
                                <button
                                    type="button"
                                    disabled={!qcForm.employee_id}
                                    onClick={(e) => submitQcInspection(e, true)}
                                    className="rounded-lg border border-[#1E4D8C] bg-[#EEF4FC] px-3.5 py-1.5 font-semibold text-[#1E4D8C] disabled:opacity-50 cursor-pointer"
                                >
                                    Simpan &amp; Tutup
                                </button>
                            </>
                        ) : (
                            <button
                                type="submit"
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                {editingQcId ? 'Simpan Perubahan' : 'Simpan Inspeksi QC'}
                            </button>
                        )}
                    </div>
                </form>
            </Modal>

            {/* Detail Defect Breakdown Modal */}
            <Modal
                open={defectDetailTarget !== null}
                onClose={() => setDefectDetailTarget(null)}
                size="lg"
                title={
                    defectDetailTarget
                        ? `Rincian Kode Defect — ${profile.department_name} (${formatDateId(defectDetailTarget.inspection_date)})`
                        : 'Rincian Kode Defect'
                }
                subtitle={
                    defectDetailTarget
                        ? `${qcStageBadge(defectDetailTarget.stage).label}${defectDetailTarget.style_code ? ` · Style ${defectDetailTarget.style_code}` : ''}`
                        : undefined
                }
            >
                {defectDetailTarget && (
                    <div className="space-y-4 text-xs">
                        <div className="grid grid-cols-3 gap-2.5">
                            <div className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                                <p className="text-[10px] uppercase text-slate-500">
                                    Total Checked Qty
                                </p>
                                <p className="font-mono text-sm font-bold text-slate-900">
                                    {defectDetailTarget.inspection_qty.toLocaleString('id-ID')} pcs
                                </p>
                            </div>
                            <div className="rounded-lg border border-red-200 bg-red-50/70 px-3 py-2">
                                <p className="text-[10px] uppercase text-red-700">Total Defect</p>
                                <p className="font-mono text-sm font-bold text-red-800">
                                    {defectDetailTarget.defect_qty.toLocaleString('id-ID')} pcs
                                </p>
                            </div>
                            <div className="rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2">
                                <p className="text-[10px] uppercase text-amber-800">% Defect</p>
                                <p className="font-mono text-sm font-bold text-amber-900">
                                    {defectDetailTarget.inspection_qty > 0
                                        ? `${((defectDetailTarget.defect_qty / defectDetailTarget.inspection_qty) * 100).toFixed(2)}%`
                                        : '0.00%'}
                                </p>
                            </div>
                        </div>

                        <div className="max-h-80 overflow-y-auto rounded-lg border border-slate-200">
                            <table className="w-full text-left text-xs">
                                <thead className="sticky top-0 border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-3 py-2">Kode</th>
                                        <th className="px-3 py-2">Kategori</th>
                                        <th className="px-3 py-2">Keterangan Defect</th>
                                        <th className="px-3 py-2 text-right">Qty</th>
                                        <th className="px-3 py-2 text-right">%</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {(defectDetailTarget.defect_breakdown_json ?? []).map((item) => (
                                        <tr key={item.code} className="hover:bg-slate-50/70">
                                            <td className="px-3 py-2 font-mono font-bold text-[#1E4D8C]">
                                                {item.code}
                                            </td>
                                            <td className="px-3 py-2 text-[11px] font-medium text-slate-600">
                                                {item.group}
                                            </td>
                                            <td className="px-3 py-2 text-slate-800">
                                                {item.label}
                                            </td>
                                            <td className="px-3 py-2 text-right font-mono font-semibold">
                                                {item.qty.toLocaleString('id-ID')}
                                            </td>
                                            <td className="px-3 py-2 text-right font-mono text-red-700">
                                                {item.pct}%
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setDefectDetailTarget(null)}
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                Tutup
                            </button>
                        </div>
                    </div>
                )}
            </Modal>

            <ConfirmDeleteModal target={deleteTarget} onClose={() => setDeleteTarget(null)} />
        </div>
    );
}
