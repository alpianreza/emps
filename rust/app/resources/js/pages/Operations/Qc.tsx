import { Head, Link, router, usePage } from '@inertiajs/react';
import { Trash2, Upload } from 'lucide-react';
import { FormEvent, useEffect, useMemo, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import CircularProgressOverlay from '../../components/CircularProgressOverlay';
import ConfirmDeleteModal, { type DeleteTarget } from '../../components/ConfirmDeleteModal';
import DateInputDdMmYyyy from '../../components/DateInputDdMmYyyy';
import EmployeePicker from '../../components/EmployeePicker';
import InfoTooltip from '../../components/InfoTooltip';
import LineSelectWithSearch from '../../components/LineSelectWithSearch';
import Modal from '../../components/Modal';
import OpScoreBoard, {
    type OpScoreBoardData,
    type OrgDeptOption,
    type OrgSectionOption,
    statusBadgeClass,
    statusLabelId,
} from '../../components/OpScoreBoard';
import PeriodFilterBar from '../../components/PeriodFilterBar';
import QcOperatorPanel, {
    type QcOperatorBoardData,
    type QcOperatorDhuImportReport,
} from '../../components/QcOperatorPanel';
import StyleDropdown from '../../components/StyleDropdown';
import { formatDateId, todayIsoLocal } from '../../lib/dateFormat';
import { useImportProgress } from '../../lib/useImportProgress';

interface ProdLineOption {
    id: number;
    code: string;
    name: string;
    active_employees_count: number;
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

interface DefectBreakdownItem {
    code: string;
    group: string;
    label: string;
    qty: number;
    pct: string;
}

interface QcDefectImportReport {
    filename: string;
    stage: string;
    sheets_scanned: number;
    daily_sheets_imported: number;
    inspections_saved: number;
    production_synced: number;
    production_waiting_target: number;
    styles_saved: number;
    skipped_locked_dates: number;
    total_checked_qty: number;
    total_defect_qty: number;
    overall_defect_pct: string | null;
    unmatched_lines: string[];
    lines_imported: string[];
    date_min: string | null;
    date_max: string | null;
    warnings: string[];
}

interface PageProps {
    canManage: boolean;
    canInvestigate: boolean;
    smvEnabled: boolean;
    month: string;
    monthLabel: string;
    periodScope?: 'monthly' | 'yearly';
    year?: number;
    availableYears?: number[];
    activeTab: 'lines' | 'operators' | 'scores' | 'inspections' | 'defects' | 'reference';
    filters: {
        search: string;
        departmentId: number | null;
        sectionId: number | null;
        operatorStatus?: string | null;
    };
    board: OpScoreBoardData;
    operatorBoard: QcOperatorBoardData;
    lineSummaries: Array<{
        department_id: number;
        department_code: string;
        department_name: string;
        active_employees_count?: number;
        supervisor_name?: string | null;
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
            primary_stage?: string | null;
            finishing_checked_qty?: number;
            finishing_defect_qty?: number;
            finishing_defect_pct?: string | null;
            endline_checked_qty?: number;
            endline_defect_qty?: number;
            endline_defect_pct?: string | null;
            endline_finishing_gap_qty?: number;
        };
    }>;
    lineLogs: Array<{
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
    rootCauses: Array<{
        id: number;
        code: string;
        name: string;
        cause_group: string;
        affects_operator_score?: boolean;
    }>;
    orders: Array<{ id: number; order_number: string; style_code: string; style_name?: string }>;
    operations: Array<{ id: number; operation_code: string; operation_name: string }>;
    departments: OrgDeptOption[];
    prodLines?: ProdLineOption[];
    sections: OrgSectionOption[];
    styles?: string[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = todayIsoLocal();

export default function QcPage({
    canManage,
    canInvestigate,
    smvEnabled,
    month,
    monthLabel,
    periodScope = 'monthly',
    year,
    availableYears = [2024, 2025, 2026, 2027],
    activeTab,
    filters,
    board,
    operatorBoard,
    lineSummaries,
    lineLogs,
    inspections,
    defects,
    defectCategories,
    rootCauses,
    orders,
    operations,
    departments,
    prodLines = [],
    styles = [],
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const qcDefectImportReport =
        flash.qcDefectImportReport && typeof flash.qcDefectImportReport === 'object'
            ? (flash.qcDefectImportReport as QcDefectImportReport)
            : null;
    const qcOperatorDhuImportReport =
        flash.qcOperatorDhuImportReport && typeof flash.qcOperatorDhuImportReport === 'object'
            ? (flash.qcOperatorDhuImportReport as QcOperatorDhuImportReport)
            : null;
    const [openOpManualSig, setOpenOpManualSig] = useState(0);
    const [openOpImportSig, setOpenOpImportSig] = useState(0);
    const resolvedYear = year ?? (Number(month.slice(0, 4)) || new Date().getFullYear());

    // QC Daily Defect (Finishing / Endline) Excel Importer state
    const [importQcModal, setImportQcModal] = useState(false);
    const [importQcFile, setImportQcFile] = useState<File | null>(null);
    const [importQcFileKey, setImportQcFileKey] = useState(0);
    const [importQcStage, setImportQcStage] = useState<'auto' | 'finishing' | 'endline'>('auto');
    const [importFilterMonthOnly, setImportFilterMonthOnly] = useState(false);
    const [importingQc, setImportingQc] = useState(false);
    const importProg = useImportProgress();

    function closeImportQcModal() {
        if (importingQc) return;
        setImportQcModal(false);
        setImportQcFile(null);
        setImportQcFileKey((k) => k + 1);
    }

    function submitQcDefectImport(e: FormEvent) {
        e.preventDefault();
        if (!importQcFile || importingQc) return;
        setImportingQc(true);
        const stageTitle =
            importQcStage === 'finishing'
                ? 'QC Finishing'
                : importQcStage === 'endline'
                  ? 'QC Endline'
                  : 'QC Finishing / Endline';
        const progressKey = importProg.start(
            `Mengimpor Laporan ${stageTitle}`,
            `Mengunggah ${importQcFile.name}...`,
        );
        const fd = new FormData();
        fd.append('qc_file', importQcFile);
        if (importQcStage !== 'auto') {
            fd.append('stage_override', importQcStage);
        }
        if (importFilterMonthOnly && month) {
            fd.append('filter_month', month);
        }
        fd.append('progress_key', progressKey);

        router.post('/qc/import-daily-defect', fd, {
            forceFormData: true,
            preserveScroll: true,
            onProgress: importProg.onUploadProgress,
            onSuccess: () => {
                setImportQcModal(false);
                setImportQcFile(null);
                setImportQcFileKey((k) => k + 1);
            },
            onFinish: () => {
                setImportingQc(false);
                importProg.finish();
            },
        });
    }

    const lineOptions: ProdLineOption[] =
        prodLines.length > 0
            ? prodLines
            : departments.map((d) => ({
                  id: d.id,
                  code: d.code,
                  name: d.name,
                  active_employees_count: 0,
              }));

    // Line overview grid search & filter (clicking any card opens dedicated Line Profile page)
    const [lineGridSearch, setLineGridSearch] = useState('');
    const [onlyWithData, setOnlyWithData] = useState(false);

    const logCountsByLine = useMemo(() => {
        const map = new Map<number, number>();
        for (const l of lineLogs) {
            map.set(l.department_id, (map.get(l.department_id) ?? 0) + 1);
        }
        return map;
    }, [lineLogs]);

    const filteredLineSummaries = useMemo(() => {
        const q = lineGridSearch.trim().toLowerCase();
        return lineSummaries.filter((ls) => {
            if (onlyWithData && !ls.summary.has_data) return false;
            if (!q) return true;
            return (
                ls.department_name.toLowerCase().includes(q) ||
                ls.department_code.toLowerCase().includes(q) ||
                (ls.supervisor_name ?? '').toLowerCase().includes(q)
            );
        });
    }, [lineSummaries, lineGridSearch, onlyWithData]);

    // Modal 1: Line QC Inspection (Non-SMV)
    // - Endline / Final AQL: form per line seperti semula + Style otomatis tersimpan & tersinkron 2 arah
    // - Inline: inspeksi per karyawan di line, mengikuti output harian line, dan karyawan yang sudah diisi hari itu hilang dari daftar
    const [lineModal, setLineModal] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);
    const [editingLineId, setEditingLineId] = useState<number | null>(null);
    const [styleManualOverride, setStyleManualOverride] = useState(false);
    const [inlineCtx, setInlineCtx] = useState<QcInlineContext | null>(null);
    const [inlineLoading, setInlineLoading] = useState(false);
    const [inlineEmpSearch, setInlineEmpSearch] = useState('');
    const [inlineContextRev, setInlineContextRev] = useState(0);
    const [inlineSavedBanner, setInlineSavedBanner] = useState<string | null>(null);
    const [lineForm, setLineForm] = useState({
        department_id: lineOptions[0] ? String(lineOptions[0].id) : '',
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

    function openNewLineModal(presetDeptId?: number) {
        const pickedLine =
            (presetDeptId ? lineOptions.find((l) => l.id === presetDeptId) : undefined) ??
            lineOptions[0];
        setEditingLineId(null);
        setStyleManualOverride(false);
        setInlineEmpSearch('');
        setInlineSavedBanner(null);
        setInlineCtx(null);
        setLineForm({
            department_id: pickedLine ? String(pickedLine.id) : '',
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
        setLineModal(true);
    }

    // Fetch QC Inline per-employee context, daily line output, & two-way synced style whenever Modal 1 is open on a line+date
    useEffect(() => {
        if (!lineModal || !lineForm.department_id || !lineForm.inspection_date) return;
        const controller = new AbortController();
        setInlineLoading(true);
        const qs = new URLSearchParams({
            department_id: lineForm.department_id,
            date: lineForm.inspection_date,
        });
        fetch(`/qc/inline-context?${qs.toString()}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal,
        })
            .then((r) => (r.ok ? (r.json() as Promise<QcInlineContext>) : null))
            .then((data) => {
                if (!data) return;
                setInlineCtx(data);
                setLineForm((prev) => {
                    const isInlineCreate = prev.stage === 'inline' && editingLineId === null;
                    const nextQty =
                        isInlineCreate && data.line_daily_output > 0
                            ? String(data.line_daily_output)
                            : prev.inspection_qty;
                    const nextStyle =
                        editingLineId === null && !styleManualOverride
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
            .catch(() => {
                // Ignore abort / transient fetch error
            })
            .finally(() => setInlineLoading(false));
        return () => controller.abort();
    }, [
        lineModal,
        lineForm.department_id,
        lineForm.inspection_date,
        lineForm.stage,
        editingLineId,
        styleManualOverride,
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
        if (!editingLineId) return null;
        const found = lineLogs.find((r) => r.id === editingLineId);
        if (!found || !found.employee_id) return null;
        return {
            id: found.employee_id,
            name: found.employee_name ?? `#${found.employee_id}`,
            code: found.employee_code ?? '',
        };
    }, [editingLineId, lineLogs]);

    const lineQcPreview = useMemo(() => {
        const iq = Number(lineForm.inspection_qty) || 0;
        const dq = Number(lineForm.defect_qty) || 0;
        const rq = Number(lineForm.rework_qty) || 0;
        if (iq <= 0) return null;
        const defPct = (dq / iq) * 100;
        const fpyPct = Math.max(0, ((iq - dq) / iq) * 100);
        const rwkPct = (rq / iq) * 100;
        return {
            defPct: defPct.toFixed(2),
            fpyPct: fpyPct.toFixed(2),
            rwkPct: rwkPct.toFixed(2),
        };
    }, [lineForm.inspection_qty, lineForm.defect_qty, lineForm.rework_qty]);

    // Modal 2: Individual SMV QC Inspection — Full Blade Parity (+ Input Style Baru & Conditional Defect Detail)
    const [smvModal, setSmvModal] = useState(false);
    const [empId, setEmpId] = useState<number | null>(null);
    const [empLabel, setEmpLabel] = useState<string | null>(null);
    const [addingNewStyle, setAddingNewStyle] = useState(false);
    const [smvForm, setSmvForm] = useState({
        production_order_id: orders[0] ? String(orders[0].id) : '',
        new_style_code: '',
        new_style_name: '',
        new_style_buyer: '',
        operation_id: operations[0] ? String(operations[0].id) : '',
        inspection_date: TODAY,
        inspection_qty: '100',
        defect_qty: '0',
        rework_qty: '0',
        defect_category_id: defectCategories[0] ? String(defectCategories[0].id) : '',
        root_cause_id: rootCauses[0] ? String(rootCauses[0].id) : '',
        investigation_status: 'verified',
        is_repeated_defect: false,
        quality_compliance_flag: true,
        notes: '',
    });

    // Modal 3: Investigate RCA Defect — Full Blade Parity
    const [invTarget, setInvTarget] = useState<{
        id: number;
        employee_name: string;
        category_name: string;
    } | null>(null);
    const [invForm, setInvForm] = useState({
        root_cause_id: rootCauses[0] ? String(rootCauses[0].id) : '',
        investigation_status: 'reattributed',
        investigation_notes: '',
    });

    function switchTab(tab: string) {
        router.get(
            '/qc',
            { month, scope: periodScope, year: resolvedYear, tab },
            { preserveState: true, preserveScroll: true },
        );
    }

    function submitLineQc(e: FormEvent, closeAfter = true) {
        e.preventDefault();
        const isInlineCreate = lineForm.stage === 'inline' && editingLineId === null;
        if (isInlineCreate && !lineForm.employee_id) return;

        const savedEmp = inlineCtx?.pending_employees.find(
            (emp) => String(emp.id) === lineForm.employee_id,
        );
        const url = editingLineId ? `/qc/line-inspections/${editingLineId}` : '/qc/line-inspections';
        router.post(
            url,
            {
                department_id: Number(lineForm.department_id),
                employee_id:
                    lineForm.stage === 'inline' && lineForm.employee_id
                        ? Number(lineForm.employee_id)
                        : null,
                inspection_date: lineForm.inspection_date,
                stage: lineForm.stage,
                production_order_id: null,
                style_code: lineForm.style_code || null,
                inspection_qty: Number(lineForm.inspection_qty),
                defect_qty: Number(lineForm.defect_qty || 0),
                rework_qty: Number(lineForm.rework_qty || 0),
                defect_category_id: lineForm.defect_category_id
                    ? Number(lineForm.defect_category_id)
                    : null,
                notes: lineForm.notes || null,
            },
            {
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    if (closeAfter || !isInlineCreate) {
                        setLineModal(false);
                        setEditingLineId(null);
                    } else {
                        setInlineSavedBanner(
                            savedEmp
                                ? `Tersimpan: ${savedEmp.full_name} (${savedEmp.employee_code}) telah dihapus dari antrean hari ini.`
                                : 'Inspeksi inline tersimpan.',
                        );
                        setLineForm((prev) => ({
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

    function submitSmvQc(e: FormEvent) {
        e.preventDefault();
        if (!empId) return;
        const dQty = Number(smvForm.defect_qty || 0);
        router.post(
            '/qc/inspections',
            {
                employee_id: empId,
                production_order_id: addingNewStyle
                    ? null
                    : smvForm.production_order_id
                      ? Number(smvForm.production_order_id)
                      : null,
                new_style_code: addingNewStyle ? smvForm.new_style_code : null,
                new_style_name: addingNewStyle ? smvForm.new_style_name : null,
                new_style_buyer: addingNewStyle ? smvForm.new_style_buyer : null,
                operation_id: Number(smvForm.operation_id),
                inspection_date: smvForm.inspection_date,
                inspection_qty: Number(smvForm.inspection_qty),
                defect_qty: dQty,
                rework_qty: dQty > 0 ? Number(smvForm.rework_qty || 0) : 0,
                defect_category_id:
                    dQty > 0 && smvForm.defect_category_id
                        ? Number(smvForm.defect_category_id)
                        : null,
                root_cause_id:
                    dQty > 0 && smvForm.root_cause_id ? Number(smvForm.root_cause_id) : null,
                investigation_status: dQty > 0 ? smvForm.investigation_status : null,
                is_repeated_defect: dQty > 0 ? smvForm.is_repeated_defect : false,
                quality_compliance_flag: smvForm.quality_compliance_flag,
                notes: smvForm.notes,
            },
            {
                onSuccess: () => {
                    setSmvModal(false);
                    setAddingNewStyle(false);
                },
            },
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
              { key: 'operators', label: 'Operator QC (DHU)' },
              { key: 'scores', label: 'Skor Kualitas (SMV)' },
              { key: 'inspections', label: 'Log Inspeksi QC' },
              { key: 'defects', label: 'Defect & Investigasi RCA' },
              { key: 'reference', label: 'Referensi Kategori & RCA' },
          ]
        : [
              { key: 'lines', label: 'Inspeksi QC Line (Non-SMV)' },
              { key: 'operators', label: 'Operator QC (DHU)' },
              { key: 'scores', label: 'Skor Kualitas Karyawan' },
              { key: 'inspections', label: 'Log Inspeksi Individu' },
              { key: 'reference', label: 'Referensi Kategori & RCA' },
          ];

    const smvDefectQtyNum = Number(smvForm.defect_qty) || 0;
    const smvInspQtyNum = Number(smvForm.inspection_qty) || 0;

    return (
        <div className="min-h-screen bg-[#F6F7F9] text-slate-900">
            <Head title="Penilaian Quality Control (QC) — EPMS" />
            <AppHeader active="qc" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-semibold tracking-[-0.015em] text-slate-900">
                            Quality Control (QC)
                        </h1>
                        <InfoTooltip text="Diinput oleh tim QC. Penilaian dihitung dari persentase cacat (defect), lolos pertama (FPY), dan rework." />
                    </div>
                    {canManage && (
                        <div className="flex flex-wrap gap-2">
                            {activeTab === 'operators' ? (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => setOpenOpManualSig((n) => n + 1)}
                                        className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                    >
                                        + Input Temuan Operator QC
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setOpenOpImportSig((n) => n + 1)}
                                        className="inline-flex items-center gap-1.5 rounded-lg border border-[#C7DCF5] bg-[#EEF4FC] px-3 py-2 text-xs font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                                    >
                                        <Upload className="h-3.5 w-3.5" aria-hidden="true" />
                                        Impor DHU Operator QC (.xls/.xlsx)
                                    </button>
                                </>
                            ) : !smvEnabled ? (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => openNewLineModal()}
                                        className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                    >
                                        + Inspeksi QC Line
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setImportQcModal(true)}
                                        className="inline-flex items-center gap-1.5 rounded-lg border border-[#C7DCF5] bg-[#EEF4FC] px-3 py-2 text-xs font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                                    >
                                        <Upload className="h-3.5 w-3.5" aria-hidden="true" />
                                        Import QC Finishing / Endline (.xlsx)
                                    </button>
                                </>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setSmvModal(true)}
                                    className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                >
                                    + Inspeksi QC Individu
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

                {qcDefectImportReport && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 px-4 py-3.5 text-xs text-emerald-950 space-y-2">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex flex-wrap items-center gap-2">
                                <span
                                    className={`rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${
                                        qcDefectImportReport.stage === 'finishing'
                                            ? 'border-emerald-300 bg-emerald-100 text-emerald-900'
                                            : 'border-indigo-300 bg-indigo-100 text-indigo-900'
                                    }`}
                                >
                                    {qcDefectImportReport.stage === 'finishing'
                                        ? 'QC Finishing (Output Bersih)'
                                        : 'QC Endline'}
                                </span>
                                <p className="font-bold text-emerald-900">
                                    Ringkasan Impor — {qcDefectImportReport.filename}
                                </p>
                            </div>
                            {qcDefectImportReport.date_min && qcDefectImportReport.date_max && (
                                <span className="rounded-md border border-emerald-200 bg-white px-2 py-0.5 font-mono text-[11px] text-emerald-800">
                                    {formatDateId(qcDefectImportReport.date_min)} s/d{' '}
                                    {formatDateId(qcDefectImportReport.date_max)}
                                </span>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-x-4 gap-y-1 text-[11px]">
                            <span>
                                Sheet harian:{' '}
                                <strong className="font-mono">
                                    {qcDefectImportReport.daily_sheets_imported}
                                </strong>
                            </span>
                            <span>
                                Inspeksi tersimpan:{' '}
                                <strong className="font-mono">
                                    {qcDefectImportReport.inspections_saved}
                                </strong>
                            </span>
                            <span>
                                Total Checked:{' '}
                                <strong className="font-mono">
                                    {qcDefectImportReport.total_checked_qty.toLocaleString('id-ID')}{' '}
                                    pcs
                                </strong>
                            </span>
                            <span>
                                Total Defect:{' '}
                                <strong className="font-mono">
                                    {qcDefectImportReport.total_defect_qty.toLocaleString('id-ID')}{' '}
                                    pcs
                                </strong>
                                {qcDefectImportReport.overall_defect_pct
                                    ? ` (${qcDefectImportReport.overall_defect_pct}%)`
                                    : ''}
                            </span>
                            <span>
                                Style tersimpan:{' '}
                                <strong className="font-mono">
                                    {qcDefectImportReport.styles_saved}
                                </strong>
                            </span>
                            {qcDefectImportReport.production_synced > 0 && (
                                <span className="text-emerald-800">
                                    Output Produksi disinkronkan:{' '}
                                    <strong className="font-mono">
                                        {qcDefectImportReport.production_synced}
                                    </strong>{' '}
                                    baris
                                </span>
                            )}
                            {qcDefectImportReport.production_waiting_target > 0 && (
                                <span className="text-amber-800">
                                    Menunggu Weekly Target:{' '}
                                    <strong className="font-mono">
                                        {qcDefectImportReport.production_waiting_target}
                                    </strong>{' '}
                                    baris
                                </span>
                            )}
                        </div>
                        {qcDefectImportReport.unmatched_lines.length > 0 && (
                            <p className="text-[11px] text-amber-800">
                                Line tidak ditemukan di master departemen:{' '}
                                <span className="font-mono">
                                    {qcDefectImportReport.unmatched_lines.join(', ')}
                                </span>
                            </p>
                        )}
                        {qcDefectImportReport.warnings.length > 0 && (
                            <div className="rounded-lg border border-amber-200 bg-amber-50/80 px-3 py-2 text-[11px] text-amber-900 space-y-0.5">
                                <p className="font-semibold">
                                    Catatan &amp; Koreksi Otomatis ({qcDefectImportReport.warnings.length}):
                                </p>
                                {qcDefectImportReport.warnings.slice(0, 6).map((w, i) => (
                                    <p key={i}>• {w}</p>
                                ))}
                                {qcDefectImportReport.warnings.length > 6 && (
                                    <p className="text-amber-700">
                                        ...dan {qcDefectImportReport.warnings.length - 6} catatan lainnya.
                                    </p>
                                )}
                            </div>
                        )}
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

                <PeriodFilterBar
                    baseUrl="/qc"
                    activeTab={activeTab}
                    periodScope={periodScope}
                    month={month}
                    year={resolvedYear}
                    availableYears={availableYears}
                    periodLabel={monthLabel}
                    extraParams={
                        activeTab === 'scores'
                            ? { search: filters.search, department_id: filters.departmentId }
                            : {}
                    }
                />

                {activeTab === 'operators' && (
                    <QcOperatorPanel
                        canManage={canManage}
                        month={month}
                        monthLabel={monthLabel}
                        resolvedYear={resolvedYear}
                        operatorBoard={operatorBoard}
                        importReport={qcOperatorDhuImportReport}
                        errors={errors}
                        openManualSignal={openOpManualSig}
                        openImportSignal={openOpImportSig}
                        onRequestDelete={(target) => setDeleteTarget(target)}
                    />
                )}

                {activeTab === 'lines' && !smvEnabled && (
                    <div className="space-y-4">
                        {/* Search & Filter Toolbar for All Active Lines */}
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-xs text-xs">
                            <div className="relative flex-1 min-w-[220px] max-w-md">
                                <input
                                    type="text"
                                    value={lineGridSearch}
                                    onChange={(e) => setLineGridSearch(e.target.value)}
                                    placeholder="Cari line / supervisor (mis. L04, Ajat, Cutting)..."
                                    className="w-full rounded-lg border border-slate-300 bg-slate-50/70 px-3 py-1.5 pr-7 text-xs focus:bg-white"
                                />
                                {lineGridSearch && (
                                    <button
                                        type="button"
                                        onClick={() => setLineGridSearch('')}
                                        className="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 cursor-pointer"
                                    >
                                        ✕
                                    </button>
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => setOnlyWithData(false)}
                                    className={`rounded-lg px-2.5 py-1 text-xs font-medium border cursor-pointer ${
                                        !onlyWithData
                                            ? 'border-[#1E4D8C] bg-[#EEF4FC] text-[#1E4D8C]'
                                            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                                    }`}
                                >
                                    Semua Line ({lineSummaries.length})
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setOnlyWithData(true)}
                                    className={`rounded-lg px-2.5 py-1 text-xs font-medium border cursor-pointer ${
                                        onlyWithData
                                            ? 'border-[#1E4D8C] bg-[#EEF4FC] text-[#1E4D8C]'
                                            : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                                    }`}
                                >
                                    Ada Data ({lineSummaries.filter((ls) => ls.summary.has_data).length})
                                </button>
                            </div>
                        </div>

                        {/* Grid of ALL Active Lines — Click opens dedicated Line Profile page */}
                        {filteredLineSummaries.length === 0 ? (
                            <div className="rounded-xl border border-slate-200 bg-white p-8 text-center text-xs text-slate-500">
                                Tidak ada line yang cocok dengan filter saat ini.
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4 text-xs">
                                {filteredLineSummaries.map((ls) => {
                                    const logsCnt = logCountsByLine.get(ls.department_id) ?? 0;
                                    const detailHref = `/qc/lines/${ls.department_id}?scope=${periodScope}&month=${month}&year=${resolvedYear}`;
                                    return (
                                        <Link
                                            key={ls.department_id}
                                            href={detailHref}
                                            className={`block text-left rounded-xl border p-4 shadow-xs transition space-y-2 ${
                                                ls.summary.has_data
                                                    ? 'border-slate-200 bg-white hover:border-[#1E4D8C] hover:shadow-sm'
                                                    : 'border-slate-200/80 bg-white/85 hover:border-[#1E4D8C]/60 hover:bg-white'
                                            }`}
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="font-bold text-slate-900 truncate">
                                                        {ls.department_name}
                                                    </p>
                                                    <p className="text-[10px] font-mono text-slate-500">
                                                        {ls.department_code}
                                                        {ls.active_employees_count
                                                            ? ` · ${ls.active_employees_count} org`
                                                            : ''}
                                                    </p>
                                                </div>
                                                {ls.summary.has_data ? (
                                                    <span className="font-mono text-[#1E4D8C] font-bold text-sm shrink-0">
                                                        {ls.summary.total_score ?? '—'}
                                                    </span>
                                                ) : (
                                                    <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-medium text-slate-500 shrink-0">
                                                        Belum ada data
                                                    </span>
                                                )}
                                            </div>

                                            {ls.supervisor_name && (
                                                <p className="text-[11px] font-medium text-slate-700 truncate">
                                                    {ls.supervisor_name}
                                                </p>
                                            )}

                                            {ls.summary.has_data ? (
                                                <div className="space-y-1">
                                                    <p className="text-[11px] text-slate-600">
                                                        {ls.summary.primary_stage === 'finishing'
                                                            ? 'Output Finishing: '
                                                            : 'Diperiksa: '}
                                                        <strong className="font-mono text-slate-800">
                                                            {ls.summary.total_inspected_qty.toLocaleString(
                                                                'id-ID',
                                                            )}
                                                        </strong>{' '}
                                                        · Def:{' '}
                                                        <strong className="font-mono">
                                                            {ls.summary.actual_defect_qty.toLocaleString(
                                                                'id-ID',
                                                            )}
                                                        </strong>{' '}
                                                        ({ls.summary.defect_rate_pct ?? '0'}%) · FPY:{' '}
                                                        {ls.summary.fpy_pct ?? '0'}%
                                                    </p>
                                                    {((ls.summary.finishing_checked_qty ?? 0) > 0 ||
                                                        (ls.summary.endline_checked_qty ?? 0) >
                                                            0) && (
                                                        <div className="flex flex-wrap items-center gap-1 text-[10px] font-mono">
                                                            {(ls.summary.finishing_checked_qty ??
                                                                0) > 0 && (
                                                                <span className="rounded bg-emerald-50 border border-emerald-200 px-1.5 py-0.5 text-emerald-800">
                                                                    Fin{' '}
                                                                    {(
                                                                        ls.summary
                                                                            .finishing_checked_qty ??
                                                                        0
                                                                    ).toLocaleString('id-ID')}{' '}
                                                                    ({ls.summary.finishing_defect_pct ?? '0'}%)
                                                                </span>
                                                            )}
                                                            {(ls.summary.endline_checked_qty ?? 0) >
                                                                0 && (
                                                                <span className="rounded bg-indigo-50 border border-indigo-200 px-1.5 py-0.5 text-indigo-800">
                                                                    End{' '}
                                                                    {(
                                                                        ls.summary
                                                                            .endline_checked_qty ??
                                                                        0
                                                                    ).toLocaleString('id-ID')}{' '}
                                                                    ({ls.summary.endline_defect_pct ?? '0'}%)
                                                                </span>
                                                            )}
                                                            {(ls.summary.endline_finishing_gap_qty ??
                                                                0) !== 0 && (
                                                                <span className="rounded bg-amber-50 border border-amber-200 px-1.5 py-0.5 text-amber-800">
                                                                    WIP{' '}
                                                                    {(ls.summary
                                                                        .endline_finishing_gap_qty ??
                                                                        0) > 0
                                                                        ? '+'
                                                                        : ''}
                                                                    {(
                                                                        ls.summary
                                                                            .endline_finishing_gap_qty ??
                                                                        0
                                                                    ).toLocaleString('id-ID')}
                                                                </span>
                                                            )}
                                                        </div>
                                                    )}
                                                </div>
                                            ) : (
                                                <p className="text-[11px] text-slate-400">
                                                    Belum ada inspeksi QC pada {monthLabel}.
                                                </p>
                                            )}

                                            <div className="pt-1.5 border-t border-slate-100 flex items-center justify-between text-[11px]">
                                                <span className="font-mono text-slate-500">
                                                    {logsCnt} log
                                                </span>
                                                <span className="font-semibold text-[#1E4D8C]">
                                                    Profil Line →
                                                </span>
                                            </div>
                                        </Link>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                )}

                {activeTab === 'scores' && (
                    <OpScoreBoard
                        baseUrl="/qc"
                        month={month}
                        monthLabel={monthLabel}
                        periodScope={periodScope}
                        year={resolvedYear}
                        hidePeriodFilter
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
                                    {canManage && <th className="px-4 py-2.5 text-right">Aksi</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {inspections.map((i) => (
                                    <tr key={i.id}>
                                        <td className="px-4 py-2.5 font-mono">
                                            {formatDateId(i.inspection_date)}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {i.employee_name} ({i.employee_code})
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">
                                            {i.order_number} · {i.operation_code}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">
                                            {i.inspection_qty} / {i.passed_first_pass_qty} FPY /{' '}
                                            {i.defect_qty} def
                                        </td>
                                        {canManage && (
                                            <td className="px-4 py-2.5 text-right">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setDeleteTarget({
                                                            url: `/qc/inspections/${i.id}/delete`,
                                                            title: 'Hapus Inspeksi QC Individu',
                                                            description: `Hapus catatan inspeksi QC milik ${i.employee_name} (${i.inspection_qty} pcs, ${i.defect_qty} defect) pada ${formatDateId(i.inspection_date)}?`,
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
                                        <td className="px-4 py-2.5 font-mono">
                                            {formatDateId(d.inspection_date)}
                                        </td>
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
                                                {statusLabelId(d.investigation_status)}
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
                                                            category_name: d.category_name,
                                                        })
                                                    }
                                                    className="rounded border border-slate-300 px-2.5 py-0.5 text-[11px] hover:bg-slate-50 cursor-pointer"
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

            {/* MODAL 1: Line QC Inspection (Non-SMV) — Endline per line + Inline per orang */}
            <Modal
                open={lineModal}
                onClose={() => {
                    setLineModal(false);
                    setEditingLineId(null);
                    setInlineSavedBanner(null);
                }}
                size="lg"
                title={
                    editingLineId
                        ? 'Edit Inspeksi QC Harian Line'
                        : lineForm.stage === 'inline'
                          ? 'Catat Inspeksi QC Inline (Per Karyawan)'
                          : 'Catat Inspeksi QC Harian Line (Non-SMV)'
                }
                subtitle={
                    lineForm.stage === 'inline'
                        ? 'Inspeksi per orang sesuai line yang dipilih; karyawan yang selesai di hari ini otomatis hilang dari daftar.'
                        : 'Diinput oleh Inspektor QC per line. Style tersimpan otomatis & dapat diperbarui sebelum periode dikunci.'
                }
            >
                <form
                    onSubmit={(e) =>
                        submitLineQc(e, !(lineForm.stage === 'inline' && !editingLineId))
                    }
                    className="space-y-4"
                >
                    {inlineSavedBanner && (
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-medium text-emerald-900">
                            {inlineSavedBanner}
                        </div>
                    )}

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <LineSelectWithSearch
                            options={lineOptions}
                            value={lineForm.department_id}
                            onChange={(nextDept) => {
                                setInlineSavedBanner(null);
                                if (editingLineId === null) {
                                    setStyleManualOverride(false);
                                }
                                setLineForm((prev) => ({
                                    ...prev,
                                    department_id: nextDept,
                                    employee_id: '',
                                }));
                            }}
                        />
                        <div>
                            <label className="block font-medium mb-1">
                                Tanggal Inspeksi *{' '}
                                <span className="text-[10px] font-normal text-slate-500">
                                    (dd/mm/yyyy)
                                </span>
                            </label>
                            <DateInputDdMmYyyy
                                required
                                ariaLabel="Tanggal Inspeksi QC"
                                value={lineForm.inspection_date}
                                onChange={(isoDate) => {
                                    setInlineSavedBanner(null);
                                    if (editingLineId === null) {
                                        setStyleManualOverride(false);
                                    }
                                    setLineForm((prev) => ({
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
                                value={lineForm.stage}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, stage: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="finishing">QC Finishing (Output Bersih — Per Line)</option>
                                <option value="endline">Endline (Akhir Line — Per Line)</option>
                                <option value="inline">Inline (Proses Line — Per Karyawan)</option>
                                <option value="final_aql">Final / AQL</option>
                            </select>
                        </div>
                        <StyleDropdown
                            value={lineForm.style_code}
                            onChange={(nextStyle) => {
                                setStyleManualOverride(true);
                                setLineForm((prev) => ({ ...prev, style_code: nextStyle }));
                            }}
                            styles={styles}
                            syncedStyle={inlineCtx?.line_style_code}
                            syncSource={inlineCtx?.line_style_source}
                            currentModule="qc"
                            label="Kode Style"
                        />
                    </div>

                    {/* INLINE STAGE: Per-Employee Selector + Auto Output Harian Line */}
                    {lineForm.stage === 'inline' && (
                        <div className="rounded-xl border border-[#C7DCF5] bg-[#EEF4FC]/45 p-3.5 space-y-3 text-xs">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <p className="font-bold text-[#1E4D8C]">
                                        Karyawan Line — Inspeksi Inline Per Orang
                                    </p>
                                    {inlineLoading ? (
                                        <p className="text-[11px] text-slate-500">
                                            Memuat daftar karyawan &amp; output line hari ini...
                                        </p>
                                    ) : inlineCtx ? (
                                        <p className="text-[11px] text-slate-600">
                                            Tersisa{' '}
                                            <strong className="font-mono text-[#1E4D8C]">
                                                {inlineCtx.pending_employees.length}
                                            </strong>{' '}
                                            dari{' '}
                                            <strong className="font-mono">
                                                {inlineCtx.total_line_employees}
                                            </strong>{' '}
                                            karyawan ·{' '}
                                            <span className="text-emerald-700 font-medium">
                                                {inlineCtx.completed_count} selesai hari ini
                                                (disembunyikan)
                                            </span>
                                        </p>
                                    ) : null}
                                </div>
                                {inlineCtx && (
                                    <span
                                        className={`rounded-md px-2.5 py-1 text-[11px] font-mono font-semibold border ${
                                            inlineCtx.line_daily_output > 0
                                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                                : 'border-amber-200 bg-amber-50 text-amber-800'
                                        }`}
                                    >
                                        {inlineCtx.line_daily_output > 0
                                            ? `Output Line Tgl Ini: ${inlineCtx.line_daily_output} pcs`
                                            : 'Output Line tgl ini belum diisi'}
                                    </span>
                                )}
                            </div>

                            {editingLineId && editingInlineEmp ? (
                                <div className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs">
                                    <span className="text-slate-500">Karyawan: </span>
                                    <strong className="text-slate-900">
                                        {editingInlineEmp.name}
                                    </strong>{' '}
                                    <span className="font-mono text-slate-500">
                                        ({editingInlineEmp.code})
                                    </span>
                                </div>
                            ) : (
                                <>
                                    <input
                                        type="text"
                                        value={inlineEmpSearch}
                                        onChange={(e) => setInlineEmpSearch(e.target.value)}
                                        placeholder="Cari nama atau NIK karyawan line..."
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                    />

                                    {inlineCtx && inlineCtx.pending_employees.length === 0 ? (
                                        <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-3 text-center text-emerald-800 font-medium">
                                            {inlineCtx.total_line_employees === 0
                                                ? 'Tidak ada karyawan aktif terdaftar di line ini.'
                                                : 'Semua karyawan di line ini sudah selesai diisi QC Inline pada tanggal tersebut!'}
                                        </div>
                                    ) : (
                                        <div className="max-h-44 overflow-y-auto rounded-lg border border-slate-200 bg-white divide-y divide-slate-100">
                                            {filteredPendingInlineEmps.length === 0 ? (
                                                <p className="px-3 py-3 text-center text-slate-400">
                                                    Tidak ada karyawan yang cocok dengan &ldquo;
                                                    {inlineEmpSearch}&rdquo;.
                                                </p>
                                            ) : (
                                                filteredPendingInlineEmps.map((emp) => {
                                                    const selected =
                                                        String(emp.id) === lineForm.employee_id;
                                                    return (
                                                        <button
                                                            key={emp.id}
                                                            type="button"
                                                            onClick={() =>
                                                                setLineForm({
                                                                    ...lineForm,
                                                                    employee_id: String(emp.id),
                                                                })
                                                            }
                                                            className={`w-full px-3 py-2 text-left flex items-center justify-between gap-2 transition cursor-pointer ${
                                                                selected
                                                                    ? 'bg-[#EEF4FC] text-[#163C72]'
                                                                    : 'hover:bg-slate-50 text-slate-800'
                                                            }`}
                                                        >
                                                            <div className="min-w-0">
                                                                <p className="font-semibold truncate">
                                                                    {emp.full_name}
                                                                </p>
                                                                <p className="text-[10px] font-mono text-slate-500">
                                                                    {emp.employee_code}
                                                                    {emp.position_name
                                                                        ? ` · ${emp.position_name}`
                                                                        : ''}
                                                                </p>
                                                            </div>
                                                            <div className="flex items-center gap-1.5 shrink-0">
                                                                {emp.attendance_status && (
                                                                    <span
                                                                        className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${statusBadgeClass(
                                                                            emp.attendance_status,
                                                                        )}`}
                                                                    >
                                                                        {emp.attendance_status ===
                                                                        'present'
                                                                            ? 'Hadir'
                                                                            : emp.attendance_status ===
                                                                                'late'
                                                                              ? 'Telat'
                                                                              : emp.attendance_status}
                                                                    </span>
                                                                )}
                                                                <span
                                                                    className={`h-4 w-4 rounded-full border flex items-center justify-center text-[10px] ${
                                                                        selected
                                                                            ? 'border-[#1E4D8C] bg-[#1E4D8C] text-white'
                                                                            : 'border-slate-300'
                                                                    }`}
                                                                >
                                                                    {selected ? '✓' : ''}
                                                                </span>
                                                            </div>
                                                        </button>
                                                    );
                                                })
                                            )}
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
                            value={lineForm.defect_category_id}
                            onChange={(e) =>
                                setLineForm({ ...lineForm, defect_category_id: e.target.value })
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
                            <label className="block font-medium mb-1">
                                Qty Diperiksa (pcs) *
                                {lineForm.stage === 'inline' &&
                                    inlineCtx &&
                                    inlineCtx.line_daily_output > 0 && (
                                        <span className="ml-1 text-[10px] font-semibold text-emerald-700">
                                            [Ikut Output Line]
                                        </span>
                                    )}
                            </label>
                            <input
                                type="number"
                                required
                                min={1}
                                value={lineForm.inspection_qty}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, inspection_qty: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Qty Defect (pcs) *</label>
                            <input
                                type="number"
                                required
                                min={0}
                                value={lineForm.defect_qty}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, defect_qty: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Qty Rework (pcs) *</label>
                            <input
                                type="number"
                                required
                                min={0}
                                value={lineForm.rework_qty}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, rework_qty: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>

                    {lineQcPreview && (
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50/70 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span className="font-semibold text-emerald-900">
                                Pratinjau Inspeksi QC:
                            </span>
                            <div className="flex flex-wrap items-center gap-3 font-mono tabular-nums text-slate-800">
                                <span>
                                    Defect <strong>{lineQcPreview.defPct}%</strong>
                                </span>
                                <span>·</span>
                                <span>
                                    FPY <strong className="text-emerald-700">{lineQcPreview.fpyPct}%</strong>
                                </span>
                                <span>·</span>
                                <span>
                                    Rework <strong>{lineQcPreview.rwkPct}%</strong>
                                </span>
                            </div>
                        </div>
                    )}

                    <div>
                        <label className="block font-medium mb-1">Catatan QC</label>
                        <input
                            type="text"
                            value={lineForm.notes}
                            onChange={(e) => setLineForm({ ...lineForm, notes: e.target.value })}
                            placeholder="Opsional (mis. banyak skip stitch di mesin obras #3)"
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => {
                                setLineModal(false);
                                setEditingLineId(null);
                                setInlineSavedBanner(null);
                            }}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            {lineForm.stage === 'inline' && !editingLineId ? 'Tutup' : 'Batal'}
                        </button>
                        {lineForm.stage === 'inline' && !editingLineId ? (
                            <>
                                <button
                                    type="button"
                                    disabled={!lineForm.employee_id}
                                    onClick={(e) => submitLineQc(e, true)}
                                    className="rounded-lg border border-[#1E4D8C] bg-white px-3.5 py-1.5 text-xs font-semibold text-[#1E4D8C] hover:bg-[#EEF4FC] disabled:opacity-40 cursor-pointer"
                                >
                                    Simpan &amp; Tutup
                                </button>
                                <button
                                    type="submit"
                                    disabled={!lineForm.employee_id}
                                    className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-40 cursor-pointer"
                                >
                                    Simpan &amp; Lanjut Berikutnya
                                </button>
                            </>
                        ) : (
                            <button
                                type="submit"
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                {editingLineId ? 'Simpan Perubahan' : 'Simpan Inspeksi Line'}
                            </button>
                        )}
                    </div>
                </form>
            </Modal>

            {/* MODAL 2: SMV QC Inspection — Full Blade Parity (+ Input Style Baru & Defect Detail) */}
            <Modal
                open={smvModal}
                onClose={() => setSmvModal(false)}
                size="lg"
                title="Catat Inspeksi QC Individu"
                subtitle="Hasil pemeriksaan kualitas per operator dan operasi (tanpa self-detection)."
            >
                <form onSubmit={submitSmvQc} className="space-y-4">
                    <div>
                        <label className="block font-medium mb-1">Operator (Karyawan) *</label>
                        <EmployeePicker
                            value={empId}
                            selectedLabel={empLabel}
                            onChange={(id, lbl) => {
                                setEmpId(id);
                                setEmpLabel(lbl);
                            }}
                        />
                    </div>

                    <div className="space-y-2">
                        <div className="flex items-center justify-between">
                            <label className="block font-medium">Production Order / Style *</label>
                            <button
                                type="button"
                                onClick={() => setAddingNewStyle((v) => !v)}
                                className="text-[11px] font-semibold text-[#1E4D8C] hover:underline cursor-pointer"
                            >
                                {addingNewStyle ? '← Pilih dari Order Tersedia' : '+ Input Style Baru'}
                            </button>
                        </div>

                        {!addingNewStyle ? (
                            <select
                                required
                                value={smvForm.production_order_id}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, production_order_id: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="">-- Pilih Order / Style --</option>
                                {orders.map((o) => (
                                    <option key={o.id} value={o.id}>
                                        {o.order_number} · {o.style_code}
                                        {o.style_name ? ` — ${o.style_name}` : ''}
                                    </option>
                                ))}
                            </select>
                        ) : (
                            <div className="rounded-lg border border-[#C7DCF5] bg-[#EEF4FC]/60 p-3 grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                                <div>
                                    <label className="block text-[11px] font-medium mb-1">
                                        Kode Style Baru *
                                    </label>
                                    <input
                                        type="text"
                                        required
                                        placeholder="STY-NEW-01"
                                        value={smvForm.new_style_code}
                                        onChange={(e) =>
                                            setSmvForm({
                                                ...smvForm,
                                                new_style_code: e.target.value,
                                            })
                                        }
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 font-mono uppercase"
                                    />
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium mb-1">
                                        Nama Style (Opsional)
                                    </label>
                                    <input
                                        type="text"
                                        placeholder="Kemeja Linen"
                                        value={smvForm.new_style_name}
                                        onChange={(e) =>
                                            setSmvForm({
                                                ...smvForm,
                                                new_style_name: e.target.value,
                                            })
                                        }
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5"
                                    />
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium mb-1">
                                        Buyer (Opsional)
                                    </label>
                                    <input
                                        type="text"
                                        placeholder="PT YoungHyun Star"
                                        value={smvForm.new_style_buyer}
                                        onChange={(e) =>
                                            setSmvForm({
                                                ...smvForm,
                                                new_style_buyer: e.target.value,
                                            })
                                        }
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5"
                                    />
                                </div>
                            </div>
                        )}
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Operasi *</label>
                            <select
                                required
                                value={smvForm.operation_id}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, operation_id: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="">-- Pilih Operasi --</option>
                                {operations.map((op) => (
                                    <option key={op.id} value={op.id}>
                                        {op.operation_code} — {op.operation_name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Tanggal Inspeksi *</label>
                            <input
                                type="date"
                                required
                                value={smvForm.inspection_date}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, inspection_date: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Qty Diperiksa (pcs) *</label>
                            <input
                                type="number"
                                required
                                min={1}
                                value={smvForm.inspection_qty}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, inspection_qty: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Qty Defect (pcs){' '}
                                {smvInspQtyNum > 0 && (
                                    <span className="font-mono text-[11px] font-normal text-slate-500">
                                        (FPY: {Math.max(0, smvInspQtyNum - smvDefectQtyNum)} pcs)
                                    </span>
                                )}
                            </label>
                            <input
                                type="number"
                                min={0}
                                value={smvForm.defect_qty}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, defect_qty: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>

                    {smvDefectQtyNum > 0 && (
                        <div className="rounded-xl border border-amber-200 bg-amber-50/50 p-3.5 space-y-3">
                            <p className="text-xs font-semibold text-amber-900">
                                Detail Defect untuk Laporan Kualitas
                            </p>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label className="block font-medium mb-1">
                                        Kategori Defect *
                                    </label>
                                    <select
                                        required
                                        value={smvForm.defect_category_id}
                                        onChange={(e) =>
                                            setSmvForm({
                                                ...smvForm,
                                                defect_category_id: e.target.value,
                                            })
                                        }
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5"
                                    >
                                        <option value="">-- Pilih Kategori --</option>
                                        {defectCategories.map((c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.code} — {c.name} ({c.severity})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="block font-medium mb-1">Root Cause *</label>
                                    <select
                                        required
                                        value={smvForm.root_cause_id}
                                        onChange={(e) =>
                                            setSmvForm({
                                                ...smvForm,
                                                root_cause_id: e.target.value,
                                            })
                                        }
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5"
                                    >
                                        <option value="">-- Pilih Root Cause --</option>
                                        {rootCauses.map((rc) => (
                                            <option key={rc.id} value={rc.id}>
                                                {rc.code} — {rc.name} ({rc.cause_group})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="block font-medium mb-1">
                                        Jumlah Rework (pcs)
                                    </label>
                                    <input
                                        type="number"
                                        min={0}
                                        value={smvForm.rework_qty}
                                        onChange={(e) =>
                                            setSmvForm({ ...smvForm, rework_qty: e.target.value })
                                        }
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="block font-medium mb-1">
                                        Status Catatan Inspeksi
                                    </label>
                                    <select
                                        value={smvForm.investigation_status}
                                        onChange={(e) =>
                                            setSmvForm({
                                                ...smvForm,
                                                investigation_status: e.target.value,
                                            })
                                        }
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5"
                                    >
                                        <option value="verified">Terverifikasi (Verified)</option>
                                        <option value="under_investigation">
                                            Dalam Investigasi
                                        </option>
                                        <option value="reattributed">Dialihkan Root Cause</option>
                                        <option value="dismissed">
                                            Dibatalkan / Tidak Berlaku
                                        </option>
                                    </select>
                                </div>
                            </div>
                            <label className="inline-flex items-center gap-2 text-xs text-amber-900 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={smvForm.is_repeated_defect}
                                    onChange={(e) =>
                                        setSmvForm({
                                            ...smvForm,
                                            is_repeated_defect: e.target.checked,
                                        })
                                    }
                                    className="rounded border-amber-400"
                                />
                                <span>Tandai sebagai Repeated Defect (Cacat Berulang)</span>
                            </label>
                        </div>
                    )}

                    <label className="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={smvForm.quality_compliance_flag}
                            onChange={(e) =>
                                setSmvForm({
                                    ...smvForm,
                                    quality_compliance_flag: e.target.checked,
                                })
                            }
                            className="rounded border-slate-300"
                        />
                        <span>Patuh standar kualitas &amp; prosedur pemeriksaan QC</span>
                    </label>

                    <div>
                        <label className="block font-medium mb-1">Catatan Inspeksi</label>
                        <input
                            type="text"
                            value={smvForm.notes}
                            onChange={(e) => setSmvForm({ ...smvForm, notes: e.target.value })}
                            placeholder="Catatan inspektor QC (opsional)..."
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
                            Simpan Inspeksi
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 3: Investigate RCA Modal — Full Blade Parity */}
            <Modal
                open={invTarget !== null}
                onClose={() => setInvTarget(null)}
                size="md"
                tone="warning"
                title={
                    invTarget
                        ? `Investigasi RCA Defect #${invTarget.id} (${invTarget.employee_name})`
                        : ''
                }
                subtitle={invTarget ? `Kategori temuan: ${invTarget.category_name}` : undefined}
            >
                {invTarget && (
                    <form onSubmit={submitInvestigation} className="space-y-3.5">
                        <div className="rounded-lg border border-[#C7DCF5] bg-[#EEF4FC]/70 px-3.5 py-2.5 text-xs text-slate-700">
                            <strong>Investigasi RCA Berbasis Bukti:</strong> Alihkan akar penyebab bila
                            defect berasal dari mesin/material/pola, atau pilih{' '}
                            <span className="font-mono font-semibold">Dismissed</span> bila kesalahan
                            input agar otomatis dikecualikan dari skor operator.
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Akar Penyebab (Root Cause) *</label>
                            <select
                                value={invForm.root_cause_id}
                                onChange={(e) =>
                                    setInvForm({ ...invForm, root_cause_id: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                {rootCauses.map((rc) => (
                                    <option key={rc.id} value={rc.id}>
                                        {rc.name} ({rc.cause_group})
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Status Investigasi *</label>
                            <select
                                value={invForm.investigation_status}
                                onChange={(e) =>
                                    setInvForm({ ...invForm, investigation_status: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="reattributed">
                                    Re-attributed (Dialihkan Root Cause)
                                </option>
                                <option value="verified">Verified (Terverifikasi)</option>
                                <option value="under_investigation">
                                    Under Investigation (Masih Dicek)
                                </option>
                                <option value="dismissed">
                                    Dismissed (Kesalahan Input / Dikecualikan)
                                </option>
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Catatan Investigasi RCA (min 5 karakter) *
                            </label>
                            <textarea
                                rows={3}
                                required
                                minLength={5}
                                value={invForm.investigation_notes}
                                onChange={(e) =>
                                    setInvForm({ ...invForm, investigation_notes: e.target.value })
                                }
                                placeholder="Tuliskan hasil verifikasi & bukti RCA..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setInvTarget(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                Simpan Investigasi
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* MODAL: Import Daily Defect QC Finishing / Endline (.xlsx) */}
            <Modal
                open={importQcModal}
                onClose={closeImportQcModal}
                size="md"
                title="Impor Laporan Cacat Harian QC (.xlsx)"
                subtitle="QC Finishing otomatis memperbarui output bersih Produksi dan style. QC Endline disimpan terpisah untuk perbandingan selisih ironing/WIP. Sheet rekap (WEEKLY/MONTHLY) dilewati otomatis."
            >
                <form onSubmit={submitQcDefectImport} className="space-y-4 text-xs">
                    <div>
                        <label className="flex items-center gap-1.5 font-medium mb-1">
                            <span>Jenis Laporan QC</span>
                            <InfoTooltip text="QC Finishing = patokan output bersih Produksi. QC Endline = inspeksi akhir line tanpa mengubah output Produksi. Typo tanggal sel B2 dikoreksi otomatis sesuai nama sheet." />
                        </label>
                        <select
                            value={importQcStage}
                            onChange={(e) =>
                                setImportQcStage(
                                    e.target.value as 'auto' | 'finishing' | 'endline',
                                )
                            }
                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                        >
                            <option value="auto">
                                Otomatis dari judul / nama berkas (Direkomendasikan)
                            </option>
                            <option value="finishing">
                                QC Finishing (Output Bersih + Sinkron Produksi)
                            </option>
                            <option value="endline">
                                QC Endline (Inspeksi Akhir Line Saja)
                            </option>
                        </select>
                    </div>

                    <div>
                        <label className="block font-medium mb-1">
                            Berkas Excel Daily Defect QC (.xlsx / .xls) *
                        </label>
                        <input
                            key={importQcFileKey}
                            type="file"
                            required
                            accept=".xlsx,.xls"
                            onChange={(e) => setImportQcFile(e.target.files?.[0] ?? null)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs file:mr-3 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-3 file:py-1 file:text-xs file:font-semibold file:text-[#1E4D8C]"
                        />
                        {errors.qc_file && (
                            <p className="mt-1.5 text-xs text-red-600">{errors.qc_file}</p>
                        )}
                    </div>

                    <label className="flex items-start gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={importFilterMonthOnly}
                            onChange={(e) => setImportFilterMonthOnly(e.target.checked)}
                            className="mt-0.5"
                        />
                        <span className="text-[11px] text-slate-700">
                            Batasi impor hanya untuk bulan aktif (
                            <strong className="font-mono">{month}</strong> · {monthLabel}). Kosongkan
                            centang untuk mengimpor seluruh sheet harian pada file.
                        </span>
                    </label>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            disabled={importingQc}
                            onClick={closeImportQcModal}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={!importQcFile || importingQc}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                        >
                            <Upload className="h-3.5 w-3.5" aria-hidden="true" />
                            {importingQc ? 'Memproses...' : 'Impor Daily Defect QC'}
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
