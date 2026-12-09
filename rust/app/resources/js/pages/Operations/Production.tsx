import { Head, Link, router, usePage } from '@inertiajs/react';
import { Trash2, Upload } from 'lucide-react';
import { FormEvent, useEffect, useMemo, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import CircularProgressOverlay from '../../components/CircularProgressOverlay';
import ConfirmDeleteModal, { type DeleteTarget } from '../../components/ConfirmDeleteModal';
import DateInputDdMmYyyy from '../../components/DateInputDdMmYyyy';
import EmployeePicker from '../../components/EmployeePicker';
import LineSelectWithSearch from '../../components/LineSelectWithSearch';
import Modal from '../../components/Modal';
import OpScoreBoard, {
    type OpScoreBoardData,
    type OrgDeptOption,
    type OrgSectionOption,
} from '../../components/OpScoreBoard';
import PeriodFilterBar from '../../components/PeriodFilterBar';
import StyleDropdown from '../../components/StyleDropdown';
import { formatDateId } from '../../lib/dateFormat';
import { useImportProgress } from '../../lib/useImportProgress';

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

interface LineLogRow {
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

interface WeeklyTargetImportReport {
    filename: string;
    sheets_scanned: number;
    targets_saved: number;
    production_records_updated: number;
    production_records_created_from_finishing: number;
    skipped_locked_dates: number;
    unmatched_lines: string[];
    lines_imported: string[];
    date_min: string | null;
    date_max: string | null;
    warnings: string[];
}

interface PageProps {
    canManage: boolean;
    smvEnabled: boolean;
    month: string;
    monthLabel: string;
    periodScope?: 'monthly' | 'yearly';
    year?: number;
    availableYears?: number[];
    activeTab: 'lines' | 'scores' | 'outputs' | 'orders' | 'downtime';
    filters: { search: string; departmentId: number | null; sectionId: number | null };
    board: OpScoreBoardData;
    lineSummaries: Array<{
        department_id: number;
        department_code: string;
        department_name: string;
        active_employees_count?: number;
        supervisor_name?: string | null;
        summary: LineProductionSummary;
    }>;
    lineLogs: LineLogRow[];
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
        department_id: number;
        department_name: string;
        operation_code: string;
        operation_name: string;
        machine_type: string | null;
        standard_smv: string;
        difficulty_level: string;
        difficulty_multiplier: string;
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
    prodLines?: ProdLineOption[];
    sections: OrgSectionOption[];
    styles?: string[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = new Date().toISOString().slice(0, 10);

export default function ProductionPage({
    canManage,
    smvEnabled,
    month,
    monthLabel,
    periodScope = 'monthly',
    year,
    availableYears = [2024, 2025, 2026, 2027],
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
    prodLines = [],
    sections,
    styles = [],
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const weeklyTargetImportReport =
        flash.weeklyTargetImportReport && typeof flash.weeklyTargetImportReport === 'object'
            ? (flash.weeklyTargetImportReport as WeeklyTargetImportReport)
            : null;
    const resolvedYear = year ?? (Number(month.slice(0, 4)) || new Date().getFullYear());

    // Weekly Target Excel Importer state
    const [importTargetModal, setImportTargetModal] = useState(false);
    const [importTargetFile, setImportTargetFile] = useState<File | null>(null);
    const [importFilterMonthOnly, setImportFilterMonthOnly] = useState(false);
    const [importingTarget, setImportingTarget] = useState(false);
    const importProg = useImportProgress();

    function submitWeeklyTargetImport(e: FormEvent) {
        e.preventDefault();
        if (!importTargetFile || importingTarget) return;
        setImportingTarget(true);
        const progressKey = importProg.start(
            'Mengimpor Weekly Target Produksi',
            `Mengunggah ${importTargetFile.name}...`,
        );
        const fd = new FormData();
        fd.append('target_file', importTargetFile);
        if (importFilterMonthOnly && month) {
            fd.append('filter_month', month);
        }
        fd.append('progress_key', progressKey);

        router.post('/production/import-weekly-target', fd, {
            forceFormData: true,
            preserveScroll: true,
            onProgress: importProg.onUploadProgress,
            onSuccess: () => {
                setImportTargetModal(false);
                setImportTargetFile(null);
            },
            onFinish: () => {
                setImportingTarget(false);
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

    // Modal 1: Create Daily Line Output (Non-SMV) — Synced with HRD Attendance + Two-Way Style Sync
    const [lineModal, setLineModal] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);
    const [editingLineId, setEditingLineId] = useState<number | null>(null);
    const [manualMpOverride, setManualMpOverride] = useState(false);
    const [styleManualOverride, setStyleManualOverride] = useState(false);
    const [mpSync, setMpSync] = useState<LineManpowerSnapshot | null>(null);
    const [mpLoading, setMpLoading] = useState(false);
    const [lineForm, setLineForm] = useState({
        department_id: lineOptions[0] ? String(lineOptions[0].id) : '',
        style_code: '',
        record_date: TODAY,
        target_output: '400',
        actual_output: '400',
        standard_manpower: String(Math.max(1, lineOptions[0]?.active_employees_count || 25)),
        actual_manpower: String(Math.max(1, lineOptions[0]?.active_employees_count || 25)),
        standard_working_minutes: '480',
        actual_working_minutes: '480',
        rework_qty: '0',
        notes: '',
    });

    function openNewLineModal(presetDeptId?: number) {
        const pickedLine =
            (presetDeptId ? lineOptions.find((l) => l.id === presetDeptId) : undefined) ??
            lineOptions[0];
        const stdMp = Math.max(1, pickedLine?.active_employees_count || 25);
        setEditingLineId(null);
        setManualMpOverride(false);
        setStyleManualOverride(false);
        setMpSync(null);
        setLineForm({
            department_id: pickedLine ? String(pickedLine.id) : '',
            style_code: '',
            record_date: TODAY,
            target_output: '400',
            actual_output: '400',
            standard_manpower: String(stdMp),
            actual_manpower: String(stdMp),
            standard_working_minutes: '480',
            actual_working_minutes: '480',
            rework_qty: '0',
            notes: '',
        });
        setLineModal(true);
    }

    // Auto-sync Manpower Hadir Aktual from HRD & Style from Production/QC whenever Line or Tanggal changes
    useEffect(() => {
        if (!lineModal || !lineForm.department_id || !lineForm.record_date) return;
        const controller = new AbortController();
        setMpLoading(true);
        const qs = new URLSearchParams({
            department_id: lineForm.department_id,
            date: lineForm.record_date,
        });
        fetch(`/production/line-manpower?${qs.toString()}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal,
        })
            .then((r) => (r.ok ? (r.json() as Promise<LineManpowerSnapshot>) : null))
            .then((data) => {
                if (!data) return;
                setMpSync(data);
                setLineForm((prev) => {
                    const nextStd =
                        editingLineId === null && data.standard_manpower > 0
                            ? String(data.standard_manpower)
                            : prev.standard_manpower;
                    const nextAct =
                        !manualMpOverride && data.has_attendance_data && data.attended_manpower > 0
                            ? String(data.attended_manpower)
                            : prev.actual_manpower;
                    const nextStyle =
                        editingLineId === null && !styleManualOverride
                            ? (data.line_style_code ?? '')
                            : prev.style_code;
                    return {
                        ...prev,
                        standard_manpower: nextStd,
                        actual_manpower: nextAct,
                        style_code: nextStyle,
                    };
                });
            })
            .catch(() => {
                // Ignore abort / transient fetch error
            })
            .finally(() => setMpLoading(false));
        return () => controller.abort();
    }, [
        lineModal,
        lineForm.department_id,
        lineForm.record_date,
        editingLineId,
        manualMpOverride,
        styleManualOverride,
    ]);

    const linePreview = useMemo(() => {
        const tgt = Number(lineForm.target_output) || 0;
        const act = Number(lineForm.actual_output) || 0;
        const stdMp = Number(lineForm.standard_manpower) || 0;
        const actMp = Number(lineForm.actual_manpower) || 0;
        const stdMin = Number(lineForm.standard_working_minutes) || 0;
        const actMin = Number(lineForm.actual_working_minutes) || 0;
        if (tgt <= 0 || stdMp <= 0 || actMp <= 0 || stdMin <= 0 || actMin <= 0) {
            return null;
        }
        const targetPct = Math.min(100, (act / tgt) * 100);
        const stdRate = tgt / (stdMp * stdMin);
        const actRate = act / (actMp * actMin);
        const prodPct = stdRate > 0 ? Math.min(100, (actRate / stdRate) * 100) : 0;
        return {
            targetPct: targetPct.toFixed(1),
            prodPct: prodPct.toFixed(1),
            consistent: targetPct >= 95,
        };
    }, [lineForm]);

    // Modal 2: Individual SMV Output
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
        sop_compliance_flag: true,
        order_completed_on_time: true,
        notes: '',
    });

    // Modal 3: Add Operation & SMV
    const [opModal, setOpModal] = useState(false);
    const [opForm, setOpForm] = useState({
        department_id: lineOptions[0] ? String(lineOptions[0].id) : '',
        section_id: '',
        operation_code: '',
        operation_name: '',
        standard_smv: '0.75',
        difficulty_level: 'medium',
        machine_type: '',
    });

    // Modal 4: Downtime
    const [dwnModal, setDwnModal] = useState(false);
    const [dwnEmpId, setDwnEmpId] = useState<number | null>(null);
    const [dwnEmpLabel, setDwnEmpLabel] = useState<string | null>(null);
    const [dwnForm, setDwnForm] = useState({
        section_id: '',
        record_date: TODAY,
        downtime_minutes: '30',
        category: 'machine_breakdown',
        reason: '',
    });

    function switchTab(tab: string) {
        router.get(
            '/production',
            { month, scope: periodScope, year: resolvedYear, tab },
            { preserveState: true, preserveScroll: true },
        );
    }

    function submitLineOutput(e: FormEvent) {
        e.preventDefault();
        const url = editingLineId
            ? `/production/line-outputs/${editingLineId}`
            : '/production/line-outputs';
        router.post(
            url,
            {
                ...lineForm,
                department_id: Number(lineForm.department_id),
                production_order_id: null,
                target_output: Number(lineForm.target_output),
                actual_output: Number(lineForm.actual_output),
                standard_manpower: Number(lineForm.standard_manpower),
                actual_manpower: Number(lineForm.actual_manpower),
                manual_manpower_override: manualMpOverride,
                standard_working_minutes: Number(lineForm.standard_working_minutes),
                actual_working_minutes: Number(lineForm.actual_working_minutes),
                rework_qty: Number(lineForm.rework_qty || 0),
            },
            { preserveState: true, preserveScroll: true, onSuccess: () => setLineModal(false) },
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
                rework_qty: Number(smvForm.rework_qty || 0),
                effective_working_minutes: Number(smvForm.effective_working_minutes || 480),
            },
            { preserveScroll: true, onSuccess: () => setSmvModal(false) },
        );
    }

    function submitOperation(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/production/operations',
            {
                ...opForm,
                department_id: Number(opForm.department_id),
                section_id: opForm.section_id ? Number(opForm.section_id) : null,
                is_active: true,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setOpModal(false);
                    setOpForm((prev) => ({
                        ...prev,
                        operation_code: '',
                        operation_name: '',
                        machine_type: '',
                    }));
                },
            },
        );
    }

    function submitDowntime(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/production/downtime',
            {
                ...dwnForm,
                employee_id: dwnEmpId,
                section_id: dwnForm.section_id ? Number(dwnForm.section_id) : null,
                downtime_minutes: Number(dwnForm.downtime_minutes),
            },
            { preserveScroll: true, onSuccess: () => setDwnModal(false) },
        );
    }

    const tabs = smvEnabled
        ? [
              { key: 'scores', label: 'Skor Produksi (SMV)' },
              { key: 'outputs', label: 'Log Output SMV' },
              { key: 'orders', label: 'Master Operasi & SMV' },
              { key: 'downtime', label: 'Log Downtime' },
          ]
        : [
              { key: 'lines', label: 'Performa Line (Non-SMV)' },
              { key: 'scores', label: 'Skor Karyawan (Line)' },
              { key: 'outputs', label: 'Log Output SMV' },
              { key: 'orders', label: 'Master Operasi & SMV' },
              { key: 'downtime', label: 'Log Downtime' },
          ];

    const isMpLockedByHrd =
        Boolean(mpSync?.has_attendance_data && (mpSync?.attended_manpower ?? 0) > 0) &&
        !manualMpOverride;

    return (
        <div className="min-h-screen bg-[#F6F7F9] text-slate-900">
            <Head title="Penilaian Produksi — EPMS" />
            <AppHeader active="production" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold tracking-[-0.015em] text-slate-900">
                            Produksi &amp; Operasional Line
                        </h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Mode aktif:{' '}
                            <span className="font-semibold text-slate-800">
                                {smvEnabled
                                    ? 'SMV Individu (Earned SMV / Jam Kerja)'
                                    : 'Line Produksi & SPV Non-SMV'}
                            </span>
                            . Manpower hadir tersinkron otomatis dari absensi HRD harian; downtime dicatat terpisah (0% penalti).
                        </p>
                    </div>
                    {canManage && (
                        <div className="flex flex-wrap gap-2">
                            {!smvEnabled ? (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => openNewLineModal()}
                                        className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                    >
                                        + Output Harian Line
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setImportTargetModal(true)}
                                        className="inline-flex items-center gap-1.5 rounded-lg border border-[#C7DCF5] bg-[#EEF4FC] px-3 py-2 text-xs font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                                    >
                                        <Upload className="h-3.5 w-3.5" aria-hidden="true" />
                                        Import Weekly Target (.xlsx)
                                    </button>
                                </>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setSmvModal(true)}
                                    className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                >
                                    + Output Individu SMV
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => setOpModal(true)}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                + Operasi &amp; SMV
                            </button>
                            <button
                                type="button"
                                onClick={() => setDwnModal(true)}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                + Downtime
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

                {weeklyTargetImportReport && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 px-4 py-3.5 text-xs text-emerald-950 space-y-2">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <p className="font-bold text-emerald-900">
                                Ringkasan Impor Weekly Target — {weeklyTargetImportReport.filename}
                            </p>
                            {weeklyTargetImportReport.date_min && weeklyTargetImportReport.date_max && (
                                <span className="rounded-md border border-emerald-200 bg-white px-2 py-0.5 font-mono text-[11px] text-emerald-800">
                                    {formatDateId(weeklyTargetImportReport.date_min)} s/d{' '}
                                    {formatDateId(weeklyTargetImportReport.date_max)}
                                </span>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-x-4 gap-y-1 text-[11px]">
                            <span>
                                Target harian tersimpan:{' '}
                                <strong className="font-mono">
                                    {weeklyTargetImportReport.targets_saved}
                                </strong>
                            </span>
                            <span>
                                Line tercakup:{' '}
                                <strong className="font-mono">
                                    {weeklyTargetImportReport.lines_imported.length}
                                </strong>{' '}
                                ({weeklyTargetImportReport.lines_imported.join(', ')})
                            </span>
                            <span>
                                Produksi diperbarui:{' '}
                                <strong className="font-mono">
                                    {weeklyTargetImportReport.production_records_updated}
                                </strong>
                            </span>
                            <span>
                                Dibuat dari QC Finishing:{' '}
                                <strong className="font-mono">
                                    {
                                        weeklyTargetImportReport.production_records_created_from_finishing
                                    }
                                </strong>
                            </span>
                            {weeklyTargetImportReport.skipped_locked_dates > 0 && (
                                <span className="text-amber-800">
                                    Tanggal terkunci dilewati:{' '}
                                    <strong className="font-mono">
                                        {weeklyTargetImportReport.skipped_locked_dates}
                                    </strong>
                                </span>
                            )}
                        </div>
                        {weeklyTargetImportReport.unmatched_lines.length > 0 && (
                            <p className="text-[11px] text-amber-800">
                                Line belum terdaftar di master departemen:{' '}
                                <span className="font-mono">
                                    {weeklyTargetImportReport.unmatched_lines.join(', ')}
                                </span>
                            </p>
                        )}
                        {weeklyTargetImportReport.warnings.length > 0 && (
                            <div className="rounded-lg border border-amber-200 bg-amber-50/80 px-3 py-2 text-[11px] text-amber-900 space-y-0.5">
                                <p className="font-semibold">
                                    Catatan &amp; Koreksi Otomatis ({weeklyTargetImportReport.warnings.length}):
                                </p>
                                {weeklyTargetImportReport.warnings.slice(0, 6).map((w, i) => (
                                    <p key={i}>• {w}</p>
                                ))}
                                {weeklyTargetImportReport.warnings.length > 6 && (
                                    <p className="text-amber-700">
                                        ...dan {weeklyTargetImportReport.warnings.length - 6} catatan lainnya.
                                    </p>
                                )}
                            </div>
                        )}
                    </div>
                )}

                <div className="flex flex-wrap items-center justify-between gap-3">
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
                </div>

                <PeriodFilterBar
                    baseUrl="/production"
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

                        {/* Grid of ALL Active Production Lines — Click opens dedicated Line Profile page */}
                        {filteredLineSummaries.length === 0 ? (
                            <div className="rounded-xl border border-slate-200 bg-white p-8 text-center text-xs text-slate-500">
                                Tidak ada line produksi yang cocok dengan filter saat ini.
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4 text-xs">
                                {filteredLineSummaries.map((ls) => {
                                    const logsCnt = logCountsByLine.get(ls.department_id) ?? 0;
                                    const detailHref = `/production/lines/${ls.department_id}?scope=${periodScope}&month=${month}&year=${resolvedYear}`;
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
                                                <>
                                                    <p className="text-[11px] text-slate-600">
                                                        Output:{' '}
                                                        <strong className="font-mono text-slate-800">
                                                            {ls.summary.total_actual_output.toLocaleString(
                                                                'id-ID',
                                                            )}
                                                        </strong>{' '}
                                                        /{' '}
                                                        {ls.summary.total_target_output.toLocaleString(
                                                            'id-ID',
                                                        )}{' '}
                                                        pcs · {ls.summary.working_days_count} hr
                                                    </p>
                                                    <p className="text-[10px] font-mono text-slate-500">
                                                        TGT {ls.summary.target_achievement_score ?? '-'} |
                                                        PRD{' '}
                                                        {ls.summary.manpower_productivity_score ?? '-'} |
                                                        CST {ls.summary.target_consistency_score ?? '-'}
                                                    </p>
                                                </>
                                            ) : (
                                                <p className="text-[11px] text-slate-400">
                                                    Belum ada input output pada {monthLabel}.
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
                        baseUrl="/production"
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

                {activeTab === 'outputs' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tanggal</th>
                                    <th className="px-4 py-2.5">Karyawan</th>
                                    <th className="px-4 py-2.5">Operasi</th>
                                    <th className="px-4 py-2.5">Output / Rework</th>
                                    <th className="px-4 py-2.5">Earned SMV</th>
                                    {canManage && <th className="px-4 py-2.5 text-right">Aksi</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {outputs.map((o) => (
                                    <tr key={o.id}>
                                        <td className="px-4 py-2.5 font-mono">
                                            {formatDateId(o.record_date)}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {o.employee_name} ({o.employee_code})
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">
                                            {o.operation_code}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">
                                            {o.actual_output} ({o.rework_qty} rwk)
                                        </td>
                                        <td className="px-4 py-2.5 font-mono font-bold">
                                            {o.earned_standard_minutes}
                                        </td>
                                        {canManage && (
                                            <td className="px-4 py-2.5 text-right">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setDeleteTarget({
                                                            url: `/production/outputs/${o.id}/delete`,
                                                            title: 'Hapus Output Produksi',
                                                            description: `Hapus catatan output ${o.actual_output} pcs milik ${o.employee_name} (${o.operation_code}) pada ${formatDateId(o.record_date)}?`,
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

                {activeTab === 'orders' && (
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-3 text-xs">
                        <div className="flex items-center justify-between">
                            <div>
                                <h3 className="font-bold text-slate-900">Master Operasi &amp; SMV</h3>
                                <p className="text-[11px] text-slate-500 mt-0.5">
                                    Daftar standar operasi &amp; SMV per bagian (modul PO dinonaktifkan sementara sesuai kebijakan operasional).
                                </p>
                            </div>
                            {canManage && (
                                <button
                                    type="button"
                                    onClick={() => setOpModal(true)}
                                    className="rounded-md border border-slate-300 px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    + Operasi Baru
                                </button>
                            )}
                        </div>
                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-2.5">
                            {operations.map((op) => (
                                <div key={op.id} className="border border-slate-200 rounded-lg p-3">
                                    <p className="font-mono font-bold text-slate-900">
                                        {op.operation_code} · SMV {op.standard_smv}
                                    </p>
                                    <p className="mt-0.5">
                                        {op.operation_name} ({op.department_name})
                                        {op.machine_type ? ` · ${op.machine_type}` : ''}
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
                                    <th className="px-4 py-2.5">Operator / Bagian</th>
                                    <th className="px-4 py-2.5">Kategori</th>
                                    <th className="px-4 py-2.5">Durasi</th>
                                    <th className="px-4 py-2.5">Atribusi Operator?</th>
                                    <th className="px-4 py-2.5">Alasan</th>
                                    {canManage && <th className="px-4 py-2.5 text-right">Aksi</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {downtimes.map((d) => (
                                    <tr key={d.id}>
                                        <td className="px-4 py-2.5 font-mono">
                                            {formatDateId(d.record_date)}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {d.employee_name ?? d.section_name ?? 'Seluruh Line'}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">{d.category}</td>
                                        <td className="px-4 py-2.5 font-mono">
                                            {d.downtime_minutes} mnt
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {d.attributable_to_operator ? 'Ya' : 'Non-Operator'}
                                        </td>
                                        <td className="px-4 py-2.5">{d.reason}</td>
                                        {canManage && (
                                            <td className="px-4 py-2.5 text-right">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setDeleteTarget({
                                                            url: `/production/downtime/${d.id}/delete`,
                                                            title: 'Hapus Catatan Downtime',
                                                            description: `Hapus catatan downtime ${d.downtime_minutes} menit (${d.category}) tanggal ${formatDateId(d.record_date)}?`,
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
            </main>

            {/* MODAL 1: Create / Edit Line Output (Non-SMV) — Synced HRD Manpower + Editable Style (No PO) */}
            <Modal
                open={lineModal}
                onClose={() => setLineModal(false)}
                size="lg"
                title={
                    editingLineId
                        ? 'Edit Output & Style Harian Line (Non-SMV)'
                        : 'Catat Output Harian Line (Non-SMV)'
                }
                subtitle="Manpower hadir disinkronkan otomatis dari absensi HRD pada tanggal yang dipilih. Kode Style dapat diubah kapan saja."
            >
                <form onSubmit={submitLineOutput} className="space-y-4">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <LineSelectWithSearch
                            options={lineOptions}
                            value={lineForm.department_id}
                            onChange={(nextDept) => {
                                if (editingLineId === null) {
                                    setStyleManualOverride(false);
                                }
                                setLineForm((prev) => ({
                                    ...prev,
                                    department_id: nextDept,
                                }));
                            }}
                        />
                        <div>
                            <label className="block font-medium mb-1">
                                Tanggal * <span className="text-[10px] font-normal text-slate-500">(dd/mm/yyyy)</span>
                            </label>
                            <DateInputDdMmYyyy
                                required
                                ariaLabel="Tanggal Output Line"
                                value={lineForm.record_date}
                                onChange={(isoDate) => {
                                    if (editingLineId === null) {
                                        setStyleManualOverride(false);
                                    }
                                    setLineForm((prev) => ({
                                        ...prev,
                                        record_date: isoDate,
                                    }));
                                }}
                            />
                        </div>
                    </div>

                    {/* HRD Attendance Manpower Sync Banner */}
                    <div
                        className={`rounded-lg border px-3.5 py-2.5 text-xs ${
                            mpSync?.has_attendance_data && mpSync.attended_manpower > 0
                                ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900'
                                : 'border-amber-200 bg-amber-50/70 text-amber-900'
                        }`}
                    >
                        {mpLoading ? (
                            <span>Menyinkronkan jumlah operator hadir dari absensi HRD...</span>
                        ) : mpSync?.has_attendance_data && mpSync.attended_manpower > 0 ? (
                            <div className="space-y-1.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span>
                                        <strong>Sinkron Absensi HRD:</strong>{' '}
                                        <strong className="font-mono">
                                            {mpSync.attended_manpower}
                                        </strong>{' '}
                                        operator hadir ({mpSync.present_count} tepat waktu,{' '}
                                        {mpSync.late_count} telat) dari{' '}
                                        <strong className="font-mono">
                                            {mpSync.standard_manpower}
                                        </strong>{' '}
                                        operator aktif
                                        {mpSync.absent_or_leave_count > 0
                                            ? ` · ${mpSync.absent_or_leave_count} tidak hadir/cuti/sakit`
                                            : ''}
                                        .
                                    </span>
                                </div>
                                <label className="inline-flex items-center gap-2 text-[11px] text-emerald-950 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={manualMpOverride}
                                        onChange={(e) => {
                                            const checked = e.target.checked;
                                            setManualMpOverride(checked);
                                            if (!checked && mpSync.attended_manpower > 0) {
                                                setLineForm((prev) => ({
                                                    ...prev,
                                                    actual_manpower: String(
                                                        mpSync.attended_manpower,
                                                    ),
                                                }));
                                            }
                                        }}
                                        className="rounded border-emerald-400"
                                    />
                                    <span>
                                        Koreksi manual manpower (mis. ada operator bantuan lintas
                                        line)
                                    </span>
                                </label>
                            </div>
                        ) : (
                            <span>
                                <strong>Absensi HRD tanggal ini belum masuk</strong> (operator aktif
                                di line: <strong className="font-mono">{mpSync?.standard_manpower ?? '—'}</strong>{' '}
                                org). Anda tetap dapat mengisi manpower hadir secara manual.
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
                                value={lineForm.target_output}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, target_output: e.target.value })
                                }
                                placeholder="Contoh: 500"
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
                                value={lineForm.actual_output}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, actual_output: e.target.value })
                                }
                                placeholder="Contoh: 485"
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
                                value={lineForm.standard_manpower}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, standard_manpower: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Manpower Hadir Aktual (org) *
                                {isMpLockedByHrd && (
                                    <span className="ml-1.5 text-[10px] font-semibold text-emerald-700">
                                        [Auto HRD]
                                    </span>
                                )}
                            </label>
                            <input
                                type="number"
                                required
                                min={1}
                                readOnly={isMpLockedByHrd}
                                value={lineForm.actual_manpower}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, actual_manpower: e.target.value })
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
                        <div>
                            <label className="block font-medium mb-1">
                                Jam Kerja Standar (menit) *
                            </label>
                            <input
                                type="number"
                                required
                                min={60}
                                max={1440}
                                value={lineForm.standard_working_minutes}
                                onChange={(e) =>
                                    setLineForm({
                                        ...lineForm,
                                        standard_working_minutes: e.target.value,
                                    })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Jam Kerja Aktual + Lembur (menit) *
                            </label>
                            <input
                                type="number"
                                required
                                min={60}
                                max={1440}
                                value={lineForm.actual_working_minutes}
                                onChange={(e) =>
                                    setLineForm({
                                        ...lineForm,
                                        actual_working_minutes: e.target.value,
                                    })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <StyleDropdown
                            value={lineForm.style_code}
                            onChange={(nextStyle) => {
                                setStyleManualOverride(true);
                                setLineForm((prev) => ({ ...prev, style_code: nextStyle }));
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
                                value={lineForm.notes}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, notes: e.target.value })
                                }
                                placeholder="Opsional (mis. ganti style siang hari, lembur 1 jam)"
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    {linePreview && (
                        <div className="rounded-lg border border-[#C7DCF5] bg-[#EEF4FC]/70 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span className="font-semibold text-[#1E4D8C]">Pratinjau Hari Ini:</span>
                            <div className="flex flex-wrap items-center gap-3 font-mono tabular-nums text-slate-800">
                                <span>
                                    Target <strong>{linePreview.targetPct}%</strong>
                                </span>
                                <span>·</span>
                                <span>
                                    Produktivitas <strong>{linePreview.prodPct}%</strong>
                                </span>
                                <span>·</span>
                                <span
                                    className={
                                        linePreview.consistent
                                            ? 'font-semibold text-emerald-700'
                                            : 'font-semibold text-amber-700'
                                    }
                                >
                                    {linePreview.consistent ? 'Konsisten ✓' : '<95%'}
                                </span>
                            </div>
                        </div>
                    )}

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setLineModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            {editingLineId ? 'Simpan Perubahan' : 'Simpan Output Line'}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 2: Individual SMV Output */}
            <Modal
                open={smvModal}
                onClose={() => setSmvModal(false)}
                size="lg"
                title="Catat Output Produksi (SMV)"
                subtitle="Catat output individu, jam kerja efektif, dan kepatuhan SOP berdasarkan operasi SMV."
            >
                <form onSubmit={submitSmvOutput} className="space-y-4">
                    <div>
                        <label className="block font-medium mb-1">Operator *</label>
                        <EmployeePicker
                            value={empId}
                            selectedLabel={empLabel}
                            onChange={(id, lbl) => {
                                setEmpId(id);
                                setEmpLabel(lbl);
                            }}
                        />
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Style / Referensi *</label>
                            <select
                                required
                                value={smvForm.production_order_id}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, production_order_id: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="">-- Pilih Style --</option>
                                {orders.map((o) => (
                                    <option key={o.id} value={o.id}>
                                        {o.style_code} — {o.style_name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Operasi &amp; SMV *</label>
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
                                        {op.operation_code} — {op.operation_name} (SMV{' '}
                                        {op.standard_smv}m)
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Tanggal *</label>
                            <input
                                type="date"
                                required
                                value={smvForm.record_date}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, record_date: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Output Aktual (Pcs) *</label>
                            <input
                                type="number"
                                required
                                min={0}
                                value={smvForm.actual_output}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, actual_output: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Rework (Pcs)</label>
                            <input
                                type="number"
                                min={0}
                                value={smvForm.rework_qty}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, rework_qty: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Jam Kerja Efektif (Mnt) *
                            </label>
                            <input
                                type="number"
                                required
                                min={1}
                                max={1440}
                                value={smvForm.effective_working_minutes}
                                onChange={(e) =>
                                    setSmvForm({
                                        ...smvForm,
                                        effective_working_minutes: e.target.value,
                                    })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>

                    <div className="flex flex-wrap gap-5 rounded-lg border border-slate-200 bg-slate-50/70 px-3.5 py-2.5 text-xs">
                        <label className="inline-flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={smvForm.sop_compliance_flag}
                                onChange={(e) =>
                                    setSmvForm({
                                        ...smvForm,
                                        sop_compliance_flag: e.target.checked,
                                    })
                                }
                                className="rounded border-slate-300"
                            />
                            <span>Patuh SOP Operasi</span>
                        </label>
                        <label className="inline-flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={smvForm.order_completed_on_time}
                                onChange={(e) =>
                                    setSmvForm({
                                        ...smvForm,
                                        order_completed_on_time: e.target.checked,
                                    })
                                }
                                className="rounded border-slate-300"
                            />
                            <span>Selesai Tepat Waktu</span>
                        </label>
                    </div>

                    <div>
                        <label className="block font-medium mb-1">Catatan</label>
                        <input
                            type="text"
                            value={smvForm.notes}
                            onChange={(e) => setSmvForm({ ...smvForm, notes: e.target.value })}
                            placeholder="Opsional..."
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
                            Simpan Output
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 3: Add Operation & SMV */}
            <Modal
                open={opModal}
                onClose={() => setOpModal(false)}
                size="md"
                title="Tambah Operasi & Standar SMV"
                subtitle="Master operasi garmen beserta nilai Standard Minute Value (SMV) dan tingkat kesulitan."
            >
                <form onSubmit={submitOperation} className="space-y-3.5">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Departemen / Line *</label>
                            <select
                                required
                                value={opForm.department_id}
                                onChange={(e) =>
                                    setOpForm({ ...opForm, department_id: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                            >
                                {lineOptions.map((d) => (
                                    <option key={d.id} value={d.id}>
                                        {d.name} ({d.code})
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Bagian (Opsional)</label>
                            <select
                                value={opForm.section_id}
                                onChange={(e) =>
                                    setOpForm({ ...opForm, section_id: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                            >
                                <option value="">-- Semua Bagian --</option>
                                {sections.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Kode Operasi *</label>
                            <input
                                type="text"
                                required
                                placeholder="OP-SEW-01"
                                value={opForm.operation_code}
                                onChange={(e) =>
                                    setOpForm({ ...opForm, operation_code: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono uppercase"
                            />
                        </div>
                        <div className="sm:col-span-2">
                            <label className="block font-medium mb-1">Nama Operasi *</label>
                            <input
                                type="text"
                                required
                                placeholder="Contoh: Pasang Kerah / Jahit Samping"
                                value={opForm.operation_name}
                                onChange={(e) =>
                                    setOpForm({ ...opForm, operation_name: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label className="block font-medium mb-1">
                                Standard SMV (Menit) *
                            </label>
                            <input
                                type="number"
                                step="0.0001"
                                min={0.01}
                                required
                                value={opForm.standard_smv}
                                onChange={(e) =>
                                    setOpForm({ ...opForm, standard_smv: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Tingkat Kesulitan *</label>
                            <select
                                value={opForm.difficulty_level}
                                onChange={(e) =>
                                    setOpForm({ ...opForm, difficulty_level: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                            >
                                <option value="easy">Mudah (1.00×)</option>
                                <option value="medium">Sedang (1.05×)</option>
                                <option value="hard">Sulit (1.12×)</option>
                                <option value="critical">Kritis (1.20×)</option>
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Tipe Mesin</label>
                            <input
                                type="text"
                                placeholder="Single Needle / Obras"
                                value={opForm.machine_type}
                                onChange={(e) =>
                                    setOpForm({ ...opForm, machine_type: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setOpModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Simpan Operasi
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 4: Downtime */}
            <Modal
                open={dwnModal}
                onClose={() => setDwnModal(false)}
                size="md"
                tone="warning"
                title="Catat Downtime Operasional"
                subtitle="Downtime non-operator (mesin rusak, tunggu material, ganti style) otomatis 0% penalti skor."
            >
                <form onSubmit={submitDowntime} className="space-y-3.5">
                    <div>
                        <label className="block font-medium mb-1">
                            Operator (Opsional — kosongkan bila downtime satu bagian/line)
                        </label>
                        <EmployeePicker
                            value={dwnEmpId}
                            selectedLabel={dwnEmpLabel}
                            onChange={(id, lbl) => {
                                setDwnEmpId(id);
                                setDwnEmpLabel(lbl);
                            }}
                        />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Bagian (Opsional)</label>
                            <select
                                value={dwnForm.section_id}
                                onChange={(e) =>
                                    setDwnForm({ ...dwnForm, section_id: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                            >
                                <option value="">-- Pilih Bagian --</option>
                                {sections.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Tanggal *</label>
                            <input
                                type="date"
                                required
                                value={dwnForm.record_date}
                                onChange={(e) =>
                                    setDwnForm({ ...dwnForm, record_date: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                            />
                        </div>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Kategori Downtime *</label>
                            <select
                                value={dwnForm.category}
                                onChange={(e) =>
                                    setDwnForm({ ...dwnForm, category: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                            >
                                <option value="machine_breakdown">
                                    Kerusakan Mesin (Non-Operator)
                                </option>
                                <option value="material_wait">
                                    Menunggu Material (Non-Operator)
                                </option>
                                <option value="style_changeover">
                                    Ganti Style / Setting (Non-Operator)
                                </option>
                                <option value="power_outage">
                                    Gangguan Listrik / Utilitas (Non-Operator)
                                </option>
                                <option value="operator_caused">Idle / Kesalahan Operator</option>
                                <option value="other">Lainnya (Non-Operator)</option>
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Durasi (Menit) *</label>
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
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                    </div>
                    <div>
                        <label className="block font-medium mb-1">
                            Keterangan / Alasan Downtime *
                        </label>
                        <textarea
                            rows={2}
                            required
                            minLength={3}
                            placeholder="Jelaskan penyebab downtime secara objektif..."
                            value={dwnForm.reason}
                            onChange={(e) => setDwnForm({ ...dwnForm, reason: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setDwnModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Simpan Downtime
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL: Import Weekly Target Sewing (.xlsx) */}
            <Modal
                open={importTargetModal}
                onClose={() => !importingTarget && setImportTargetModal(false)}
                size="md"
                title="Import Weekly Target Sewing (.xlsx)"
                subtitle="Unggah file jadwal target per line untuk menghitung target harian dan menyinkronkan dengan output QC Finishing."
            >
                <form onSubmit={submitWeeklyTargetImport} className="space-y-4 text-xs">
                    <div className="rounded-xl border border-[#C7DCF5] bg-[#EEF4FC]/60 p-3.5 text-[11px] text-slate-700 space-y-1.5">
                        <p className="font-semibold text-[#1E4D8C]">
                            Rumus Target Harian &amp; Sinkronisasi Otomatis
                        </p>
                        <p>
                            • Setiap target per 20 menit dikalikan jumlah slot jam kerja (default{' '}
                            <strong className="font-mono">24 slot = 8 jam / 20 menit</strong>),
                            misalnya <strong className="font-mono">50 × 24 = 1.200 pcs/hari</strong>.
                        </p>
                        <p>
                            • Output aktual line diambil otomatis dari laporan{' '}
                            <strong>QC Finishing</strong> — Anda bebas mengimpor Weekly Target
                            maupun QC Finishing terlebih dahulu (urutan tidak masalah).
                        </p>
                        <p>
                            • Catatan changeover pada baris <em>hasil</em> (mis.{' '}
                            <span className="font-mono">s#981</span>,{' '}
                            <span className="font-mono">mini</span>) dan typo drag-down tahun Excel
                            ditangani otomatis.
                        </p>
                    </div>

                    <div>
                        <label className="block font-medium mb-1">
                            Berkas Excel Weekly Target (.xlsx / .xls) *
                        </label>
                        <input
                            type="file"
                            required
                            accept=".xlsx,.xls"
                            onChange={(e) => setImportTargetFile(e.target.files?.[0] ?? null)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs file:mr-3 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-3 file:py-1 file:text-xs file:font-semibold file:text-[#1E4D8C]"
                        />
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
                            centang untuk mengimpor seluruh tanggal yang tersedia di file Excel.
                        </span>
                    </label>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            disabled={importingTarget}
                            onClick={() => setImportTargetModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={!importTargetFile || importingTarget}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                        >
                            <Upload className="h-3.5 w-3.5" aria-hidden="true" />
                            {importingTarget ? 'Memproses...' : 'Impor Weekly Target'}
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
