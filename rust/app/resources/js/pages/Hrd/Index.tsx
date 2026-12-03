import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

interface SharedUser {
    id: number;
    name: string;
    email: string | null;
    username: string | null;
    roles: string[];
    permissions: string[];
}

interface DepartmentOption {
    id: number;
    code: string;
    name: string;
}

interface EmployeeSummary {
    id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    section_name: string | null;
    position_name: string | null;
    employment_status: string;
}

interface IndicatorScore {
    code: string;
    name: string;
    weight_pct: string;
    score: string | null;
    weighted_score: string | null;
    detail: string;
}

interface HrdMetrics {
    scheduled_working_days: number;
    attendance_records_count: number;
    attended_days: number;
    present_on_time_days: number;
    late_days: number;
    total_late_minutes: number;
    excused_leave_days: number;
    sick_verified_days: number;
    unexcused_absent_days: number;
    active_disciplinary_count: number;
    mandatory_trainings_total: number;
    mandatory_trainings_completed: number;
    core_documents_fulfilled: number;
    expected_attended_minutes: number;
    compliant_worked_minutes: number;
    uncapped_total_score: string | null;
    alpha_score_cap: string | null;
    alpha_score_cap_applied: boolean;
}

interface HrdEvaluation {
    is_complete: boolean;
    status: string;
    total_score: string | null;
    missing_reasons: string[];
    indicators: IndicatorScore[];
    metrics: HrdMetrics;
    profile_code: string | null;
}

interface ScoreRow {
    employee: EmployeeSummary;
    evaluation: HrdEvaluation;
}

interface AttendanceLogRow {
    id: number;
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    section_name: string | null;
    attendance_date: string;
    clock_in: string | null;
    clock_out: string | null;
    late_minutes: number;
    early_leave_minutes: number;
    actual_work_minutes: number;
    status: string;
    status_label: string;
    source: string;
    is_locked: boolean;
    notes: string | null;
}

interface LeaveRow {
    id: number;
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    leave_type: string;
    leave_type_label: string;
    start_date: string;
    end_date: string;
    total_days: number;
    approval_status: string;
    reason: string;
    approved_by_name: string | null;
}

interface DisciplinaryRow {
    id: number;
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    letter_type: string;
    letter_type_label: string;
    letter_number: string;
    issued_date: string;
    valid_until: string | null;
    violation_category: string;
    description: string;
    status: string;
    issued_by_name: string | null;
}

interface TrainingRow {
    id: number;
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    training_code: string;
    training_name: string;
    category: string;
    scheduled_date: string;
    completed_date: string | null;
    is_mandatory: boolean;
    completion_status: string;
    score: string | null;
}

interface Paginated<T> {
    rows: T[];
    page: number;
    last_page: number;
    total: number;
}

interface FingerprintReport {
    matched_employees: number;
    security_employees: number;
    imported: number;
    schedules_written: number;
    present_days: number;
    late_days: number;
    absent_days: number;
    morning_overtime_days: number;
    holiday_overtime_days: number;
    security_shifts_imported: number;
    unmatched_pins: string[];
    date_from: string | null;
    date_to: string | null;
}

interface RetroEntry {
    employee_code: string;
    employee_name: string;
    department: string;
    date: string;
    source_date: string;
    streak_label: string;
    diagnosis: string;
}

interface ConflictEntry {
    employee_code: string;
    employee_name: string;
    department: string;
    date: string;
    excel_block: string;
    excel_detail: string;
    db_status_label: string;
    clock_in: string | null;
    clock_out: string | null;
}

interface AbsenceExcelReport {
    dry_run: boolean;
    filename: string;
    filter_month: string | null;
    total_sheets_in_workbook: number;
    total_date_sheets_found: number;
    processed_sheets: { sheet: string; date: string; total: number }[];
    date_from: string | null;
    date_to: string | null;
    total_rows_parsed: number;
    matched_rows: number;
    matched_employees: number;
    merged_multiline_diagnoses: number;
    counts_by_block: Record<string, number>;
    counts_by_leave_label: Record<string, number>;
    records_to_write: number;
    reconciled_from_absent: number;
    confirmed_absent: number;
    leave_spans_count: number;
    retroactive_reclassifications_count: number;
    retroactive_reclassifications: RetroEntry[];
    conflicts_count: number;
    conflicts: ConflictEntry[];
    skipped_locked: number;
    unmatched_niks: string[];
}

interface PageProps {
    auth: { user: SharedUser | null };
    canManage: boolean;
    filters: {
        month: string;
        periodLabel: string;
        tab: string;
        search: string;
        departmentId: number | null;
        status: string | null;
        page: number;
    };
    summary: {
        total_employees: number;
        complete_count: number;
        pending_count: number;
        avg_hrd_score: string | null;
        pending_leave_count: number;
        active_sp_count: number;
    };
    departments: DepartmentOption[];
    scores: Paginated<ScoreRow> | null;
    attendance: Paginated<AttendanceLogRow> | null;
    leaves: Paginated<LeaveRow> | null;
    disciplinary: Paginated<DisciplinaryRow> | null;
    training: Paginated<TrainingRow> | null;
    detail: ScoreRow | null;
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TABS = [
    { id: 'scores', label: 'Skor 7-Indikator' },
    { id: 'attendance', label: 'Log Absensi' },
    { id: 'leaves', label: 'Cuti & Sakit Resmi' },
    { id: 'disciplinary', label: 'Disiplin (SP)' },
    { id: 'training', label: 'Pelatihan' },
] as const;

const ATTENDANCE_STATUS_OPTIONS = [
    { value: '', label: 'Semua Status' },
    { value: 'present', label: 'Hadir Tepat Waktu' },
    { value: 'late', label: 'Terlambat' },
    { value: 'excused_leave', label: 'Cuti / Izin Resmi' },
    { value: 'sick_verified', label: 'Sakit (Surat Dokter)' },
    { value: 'unexcused_absent', label: 'Mangkir (Alpha)' },
    { value: 'holiday', label: 'Hari Libur' },
];

function statusBadgeClass(status: string): string {
    switch (status) {
        case 'present':
        case 'approved':
        case 'completed':
            return 'bg-emerald-50 text-emerald-700 ring-emerald-600/20';
        case 'late':
        case 'pending':
        case 'in_progress':
            return 'bg-amber-50 text-amber-700 ring-amber-600/20';
        case 'excused_leave':
        case 'sick_verified':
        case 'assigned':
            return 'bg-sky-50 text-sky-700 ring-sky-600/20';
        case 'unexcused_absent':
        case 'rejected':
        case 'active':
        case 'failed':
            return 'bg-red-50 text-red-700 ring-red-600/20';
        default:
            return 'bg-slate-100 text-slate-700 ring-slate-500/20';
    }
}

export default function HrdIndex({
    canManage,
    filters,
    summary,
    departments,
    scores,
    attendance,
    leaves,
    disciplinary,
    training,
    detail,
}: PageProps) {
    const page = usePage<PageProps>();
    const user = page.props.auth.user;
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;

    const toast = typeof flash.toast === 'string' ? flash.toast : null;
    const fingerprintReport =
        flash.fingerprintReport && typeof flash.fingerprintReport === 'object'
            ? (flash.fingerprintReport as FingerprintReport)
            : null;
    const absencePreview =
        flash.absencePreview && typeof flash.absencePreview === 'object'
            ? (flash.absencePreview as AbsenceExcelReport)
            : null;
    const absenceImportReport =
        flash.absenceImportReport && typeof flash.absenceImportReport === 'object'
            ? (flash.absenceImportReport as AbsenceExcelReport)
            : null;

    const [searchInput, setSearchInput] = useState(filters.search);
    const [showFpModal, setShowFpModal] = useState(false);
    const [fpFile, setFpFile] = useState<File | null>(null);
    const [fpBusy, setFpBusy] = useState(false);

    const [showExcelModal, setShowExcelModal] = useState(false);
    const [excelFile, setExcelFile] = useState<File | null>(null);
    const [excelFilterMonth, setExcelFilterMonth] = useState(true);
    const [excelBusy, setExcelBusy] = useState(false);

    function visitHrd(overrides: Record<string, string | number | null | undefined>) {
        const merged: Record<string, string | number> = {};
        const nextMonth = overrides.month !== undefined ? overrides.month : filters.month;
        const nextTab = overrides.tab !== undefined ? overrides.tab : filters.tab;
        const nextSearch = overrides.search !== undefined ? overrides.search : searchInput;
        const nextDept =
            overrides.department_id !== undefined ? overrides.department_id : filters.departmentId;
        const nextStatus = overrides.status !== undefined ? overrides.status : filters.status;
        const nextPage = overrides.page !== undefined ? overrides.page : 1;
        const nextDetail =
            overrides.detail !== undefined ? overrides.detail : detail?.employee.id ?? null;

        if (nextMonth) merged.month = nextMonth;
        if (nextTab && nextTab !== 'scores') merged.tab = nextTab;
        if (nextSearch) merged.search = String(nextSearch).trim();
        if (nextDept) merged.department_id = nextDept;
        if (nextStatus && nextTab === 'attendance') merged.status = nextStatus;
        if (nextPage && Number(nextPage) > 1) merged.page = nextPage;
        if (nextDetail) merged.detail = nextDetail;

        router.get('/hrd', merged, { preserveState: true, preserveScroll: true });
    }

    function submitFingerprint(e: React.FormEvent) {
        e.preventDefault();
        if (!fpFile) return;
        setFpBusy(true);
        router.post(
            '/hrd/import-fingerprint',
            { csv_file: fpFile },
            {
                forceFormData: true,
                preserveState: true,
                preserveScroll: true,
                onFinish: () => setFpBusy(false),
                onSuccess: () => setFpFile(null),
            },
        );
    }

    function submitAbsencePreview(e: React.FormEvent) {
        e.preventDefault();
        if (!excelFile) return;
        setExcelBusy(true);
        router.post(
            '/hrd/import-absence-excel/preview',
            {
                absence_excel_file: excelFile,
                filter_month: excelFilterMonth ? filters.month : '',
            },
            {
                forceFormData: true,
                preserveState: true,
                preserveScroll: true,
                onFinish: () => setExcelBusy(false),
            },
        );
    }

    function submitAbsenceImport() {
        if (!excelFile) return;
        setExcelBusy(true);
        router.post(
            '/hrd/import-absence-excel',
            {
                absence_excel_file: excelFile,
                filter_month: excelFilterMonth ? filters.month : '',
            },
            {
                forceFormData: true,
                preserveState: true,
                preserveScroll: true,
                onFinish: () => setExcelBusy(false),
                onSuccess: () => setExcelFile(null),
            },
        );
    }

    const activePagination =
        filters.tab === 'scores'
            ? scores
            : filters.tab === 'attendance'
              ? attendance
              : filters.tab === 'leaves'
                ? leaves
                : filters.tab === 'disciplinary'
                  ? disciplinary
                  : training;

    return (
        <>
            <Head title="Penilaian HRD — EPMS | PT YoungHyun Star" />
            <div className="min-h-screen bg-slate-50 text-slate-900">
                <header className="bg-white border-b border-slate-200">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
                        <div className="flex items-center gap-6">
                            <Link href="/dashboard" className="flex items-center gap-3">
                                <img
                                    src="/images/logo-yhs-icon.png"
                                    alt="YHS"
                                    className="h-8 w-8 object-contain"
                                />
                                <div>
                                    <p className="text-sm font-semibold text-slate-900 leading-tight">
                                        EPMS PT YoungHyun Star
                                    </p>
                                    <p className="text-[11px] text-slate-500">
                                        Laravel for Rust · Wave 1
                                    </p>
                                </div>
                            </Link>

                            <nav className="hidden sm:flex items-center gap-1 text-xs font-medium">
                                <Link
                                    href="/dashboard"
                                    className="rounded-lg px-3 py-1.5 text-slate-600 hover:bg-slate-100 hover:text-slate-900"
                                >
                                    Dashboard
                                </Link>
                                <Link
                                    href="/hrd"
                                    className="rounded-lg px-3 py-1.5 bg-slate-900 text-white"
                                >
                                    Penilaian HRD
                                </Link>
                            </nav>
                        </div>

                        <div className="flex items-center gap-4">
                            {user && (
                                <div className="text-right hidden sm:block">
                                    <p className="text-xs font-semibold text-slate-900">
                                        {user.name}
                                    </p>
                                    <p className="text-[11px] text-slate-500 font-mono">
                                        {user.username ?? user.email}
                                    </p>
                                </div>
                            )}
                            <Form action="/logout" method="post">
                                {({ processing }) => (
                                    <button
                                        type="submit"
                                        disabled={processing}
                                        className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer disabled:opacity-50"
                                    >
                                        Keluar
                                    </button>
                                )}
                            </Form>
                        </div>
                    </div>
                </header>

                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div>
                            <h1 className="text-xl font-semibold text-slate-900">
                                Penilaian HRD (Data-Driven)
                            </h1>
                            <p className="text-xs text-slate-500 mt-0.5">
                                Periode <span className="font-semibold text-slate-700">{filters.periodLabel}</span> · 7 Indikator
                                Otomatis dari Absensi, Cuti/Sakit Sah, Disiplin SP, Pelatihan &amp; Administrasi
                            </p>
                        </div>

                        {canManage && (
                            <div className="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => setShowFpModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    Impor Fingerprint CSV
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setShowExcelModal(true)}
                                    className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                                >
                                    Impor Rekap Absen (.xlsx)
                                </button>
                            </div>
                        )}
                    </div>

                    {toast && (
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-900">
                            {toast}
                        </div>
                    )}

                    {/* Summary KPI Cards */}
                    <div className="grid grid-cols-2 lg:grid-cols-5 gap-3">
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                                Data Lengkap
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums text-emerald-700">
                                {summary.complete_count}
                                <span className="text-xs font-normal text-slate-400">
                                    {' '}
                                    / {summary.total_employees}
                                </span>
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                                Pending Assessment
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums text-amber-600">
                                {summary.pending_count}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                                Rata-rata Skor (Hal.)
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums text-slate-900">
                                {summary.avg_hrd_score ?? '—'}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                                Cuti Pending
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums text-sky-700">
                                {summary.pending_leave_count}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                                SP Aktif Periode
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums text-red-700">
                                {summary.active_sp_count}
                            </p>
                        </div>
                    </div>

                    {/* Filters & Tabs */}
                    <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
                        <div className="border-b border-slate-200 px-4 pt-3 flex flex-wrap items-center justify-between gap-3">
                            <div className="flex flex-wrap gap-1">
                                {TABS.map((t) => {
                                    const active = filters.tab === t.id;
                                    return (
                                        <button
                                            key={t.id}
                                            type="button"
                                            onClick={() =>
                                                visitHrd({ tab: t.id, page: 1, detail: null })
                                            }
                                            className={`px-3 py-2 text-xs font-semibold border-b-2 transition-colors cursor-pointer ${
                                                active
                                                    ? 'border-indigo-600 text-indigo-700'
                                                    : 'border-transparent text-slate-500 hover:text-slate-800'
                                            }`}
                                        >
                                            {t.label}
                                        </button>
                                    );
                                })}
                            </div>

                            <div className="flex flex-wrap items-center gap-2 pb-3">
                                <input
                                    type="month"
                                    value={filters.month}
                                    onChange={(e) =>
                                        visitHrd({ month: e.target.value, page: 1, detail: null })
                                    }
                                    className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs bg-white"
                                />
                                <select
                                    value={filters.departmentId ?? ''}
                                    onChange={(e) =>
                                        visitHrd({
                                            department_id: e.target.value
                                                ? Number(e.target.value)
                                                : null,
                                            page: 1,
                                        })
                                    }
                                    className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs bg-white max-w-48"
                                >
                                    <option value="">Semua Departemen</option>
                                    {departments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </select>
                                {filters.tab === 'attendance' && (
                                    <select
                                        value={filters.status ?? ''}
                                        onChange={(e) =>
                                            visitHrd({ status: e.target.value || null, page: 1 })
                                        }
                                        className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs bg-white"
                                    >
                                        {ATTENDANCE_STATUS_OPTIONS.map((opt) => (
                                            <option key={opt.value} value={opt.value}>
                                                {opt.label}
                                            </option>
                                        ))}
                                    </select>
                                )}
                                <form
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        visitHrd({ search: searchInput, page: 1 });
                                    }}
                                    className="flex items-center gap-1"
                                >
                                    <input
                                        type="text"
                                        value={searchInput}
                                        onChange={(e) => setSearchInput(e.target.value)}
                                        placeholder="Cari Nama / NIK Karyawan..."
                                        className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs w-48"
                                    />
                                    <button
                                        type="submit"
                                        className="rounded-lg border border-slate-300 bg-slate-100 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-200 cursor-pointer"
                                    >
                                        Cari
                                    </button>
                                </form>
                            </div>
                        </div>

                        {/* Tab 1: Scores */}
                        {filters.tab === 'scores' && scores && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Karyawan</th>
                                            <th className="px-4 py-3">Departemen</th>
                                            <th className="px-4 py-3 text-center">Ringkasan Hadir</th>
                                            <th className="px-4 py-3 text-center">Alpha</th>
                                            <th className="px-4 py-3 text-center">Status</th>
                                            <th className="px-4 py-3 text-right">Skor HRD</th>
                                            <th className="px-4 py-3 text-right">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {scores.rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={7}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Tidak ada karyawan sesuai filter.
                                                </td>
                                            </tr>
                                        ) : (
                                            scores.rows.map(({ employee, evaluation }) => (
                                                <tr key={employee.id} className="hover:bg-slate-50/80">
                                                    <td className="px-4 py-3">
                                                        <p className="font-semibold text-slate-900">
                                                            {employee.full_name}
                                                        </p>
                                                        <p className="text-[11px] font-mono text-slate-500">
                                                            {employee.employee_code}
                                                            {employee.position_name
                                                                ? ` · ${employee.position_name}`
                                                                : ''}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3 text-slate-700">
                                                        {employee.department_name}
                                                    </td>
                                                    <td className="px-4 py-3 text-center font-mono tabular-nums text-slate-700">
                                                        {evaluation.is_complete ? (
                                                            <span>
                                                                H:{evaluation.metrics.present_on_time_days}{' '}
                                                                T:{evaluation.metrics.late_days} S/C:
                                                                {evaluation.metrics.sick_verified_days +
                                                                    evaluation.metrics
                                                                        .excused_leave_days}
                                                            </span>
                                                        ) : (
                                                            <span className="text-slate-400">—</span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-center font-mono tabular-nums">
                                                        {evaluation.is_complete ? (
                                                            <span
                                                                className={
                                                                    evaluation.metrics
                                                                        .unexcused_absent_days > 0
                                                                        ? 'font-semibold text-red-700'
                                                                        : 'text-slate-500'
                                                                }
                                                            >
                                                                {
                                                                    evaluation.metrics
                                                                        .unexcused_absent_days
                                                                }
                                                                h
                                                            </span>
                                                        ) : (
                                                            <span className="text-slate-400">—</span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-center">
                                                        {evaluation.is_complete ? (
                                                            <span className="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset bg-emerald-50 text-emerald-700 ring-emerald-600/20">
                                                                COMPLETE
                                                            </span>
                                                        ) : (
                                                            <span className="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset bg-amber-50 text-amber-700 ring-amber-600/20">
                                                                PENDING
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right font-mono tabular-nums font-semibold">
                                                        {evaluation.total_score ? (
                                                            <div className="inline-flex items-center gap-1.5">
                                                                {evaluation.metrics
                                                                    .alpha_score_cap_applied && (
                                                                    <span
                                                                        title={`Dibatasi Alpha Cap ${evaluation.metrics.alpha_score_cap}`}
                                                                        className="rounded bg-red-100 px-1.5 py-0.5 text-[10px] font-bold text-red-700"
                                                                    >
                                                                        CAP
                                                                    </span>
                                                                )}
                                                                <span className="text-sm text-slate-900">
                                                                    {evaluation.total_score}
                                                                </span>
                                                            </div>
                                                        ) : (
                                                            <span className="text-slate-400">—</span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                visitHrd({
                                                                    page: filters.page,
                                                                    detail: employee.id,
                                                                })
                                                            }
                                                            className="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                                                        >
                                                            Rincian
                                                        </button>
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {/* Tab 2: Attendance Logs */}
                        {filters.tab === 'attendance' && attendance && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Tanggal</th>
                                            <th className="px-4 py-3">Karyawan</th>
                                            <th className="px-4 py-3">Departemen</th>
                                            <th className="px-4 py-3 text-center">Masuk / Pulang</th>
                                            <th className="px-4 py-3 text-center">Telat / Efektif</th>
                                            <th className="px-4 py-3">Status</th>
                                            <th className="px-4 py-3">Sumber</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {attendance.rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={7}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Belum ada log absensi pada periode ini.
                                                </td>
                                            </tr>
                                        ) : (
                                            attendance.rows.map((row) => (
                                                <tr key={row.id} className="hover:bg-slate-50/80">
                                                    <td className="px-4 py-2.5 font-mono text-slate-700">
                                                        {row.attendance_date}
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <p className="font-semibold text-slate-900">
                                                            {row.full_name}
                                                        </p>
                                                        <p className="text-[11px] font-mono text-slate-500">
                                                            {row.employee_code}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-2.5 text-slate-700">
                                                        {row.department_name}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-center font-mono tabular-nums text-slate-700">
                                                        {row.clock_in ?? '--:--'} /{' '}
                                                        {row.clock_out ?? '--:--'}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-center font-mono tabular-nums text-slate-600">
                                                        {row.late_minutes}m /{' '}
                                                        {row.actual_work_minutes}m
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <span
                                                            className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusBadgeClass(row.status)}`}
                                                        >
                                                            {row.status_label}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-2.5 text-[11px] text-slate-500 font-mono">
                                                        {row.source}
                                                        {row.is_locked ? ' [LOCK]' : ''}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {/* Tab 3: Leaves */}
                        {filters.tab === 'leaves' && leaves && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Karyawan</th>
                                            <th className="px-4 py-3">Departemen</th>
                                            <th className="px-4 py-3">Jenis</th>
                                            <th className="px-4 py-3">Periode</th>
                                            <th className="px-4 py-3 text-center">Hari</th>
                                            <th className="px-4 py-3">Status</th>
                                            <th className="px-4 py-3">Keterangan</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {leaves.rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={7}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Belum ada data cuti atau sakit resmi.
                                                </td>
                                            </tr>
                                        ) : (
                                            leaves.rows.map((row) => (
                                                <tr key={row.id} className="hover:bg-slate-50/80">
                                                    <td className="px-4 py-2.5">
                                                        <p className="font-semibold text-slate-900">
                                                            {row.full_name}
                                                        </p>
                                                        <p className="text-[11px] font-mono text-slate-500">
                                                            {row.employee_code}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-2.5 text-slate-700">
                                                        {row.department_name}
                                                    </td>
                                                    <td className="px-4 py-2.5 font-medium text-slate-800">
                                                        {row.leave_type_label}
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono text-slate-600">
                                                        {row.start_date} s/d {row.end_date}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-center font-mono font-semibold tabular-nums">
                                                        {row.total_days}h
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <span
                                                            className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusBadgeClass(row.approval_status)}`}
                                                        >
                                                            {row.approval_status}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-2.5 text-slate-600 max-w-xs truncate">
                                                        {row.reason}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {/* Tab 4: Disciplinary */}
                        {filters.tab === 'disciplinary' && disciplinary && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Karyawan</th>
                                            <th className="px-4 py-3">Jenis &amp; No. Surat</th>
                                            <th className="px-4 py-3">Masa Berlaku</th>
                                            <th className="px-4 py-3">Kategori</th>
                                            <th className="px-4 py-3">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {disciplinary.rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={5}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Tidak ada catatan surat peringatan (SP).
                                                </td>
                                            </tr>
                                        ) : (
                                            disciplinary.rows.map((row) => (
                                                <tr key={row.id} className="hover:bg-slate-50/80">
                                                    <td className="px-4 py-2.5">
                                                        <p className="font-semibold text-slate-900">
                                                            {row.full_name}
                                                        </p>
                                                        <p className="text-[11px] font-mono text-slate-500">
                                                            {row.employee_code} ·{' '}
                                                            {row.department_name}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <p className="font-semibold text-slate-900">
                                                            {row.letter_type_label}
                                                        </p>
                                                        <p className="text-[11px] font-mono text-slate-500">
                                                            {row.letter_number}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono text-slate-600">
                                                        {row.issued_date} s/d{' '}
                                                        {row.valid_until ?? '—'}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-slate-700">
                                                        {row.violation_category}
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <span
                                                            className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusBadgeClass(row.status)}`}
                                                        >
                                                            {row.status}
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {/* Tab 5: Training */}
                        {filters.tab === 'training' && training && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Karyawan</th>
                                            <th className="px-4 py-3">Pelatihan</th>
                                            <th className="px-4 py-3">Jadwal</th>
                                            <th className="px-4 py-3 text-center">Wajib</th>
                                            <th className="px-4 py-3">Status</th>
                                            <th className="px-4 py-3 text-right">Nilai</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {training.rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={6}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Belum ada catatan pelatihan.
                                                </td>
                                            </tr>
                                        ) : (
                                            training.rows.map((row) => (
                                                <tr key={row.id} className="hover:bg-slate-50/80">
                                                    <td className="px-4 py-2.5">
                                                        <p className="font-semibold text-slate-900">
                                                            {row.full_name}
                                                        </p>
                                                        <p className="text-[11px] font-mono text-slate-500">
                                                            {row.employee_code} ·{' '}
                                                            {row.department_name}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <p className="font-semibold text-slate-900">
                                                            {row.training_name}
                                                        </p>
                                                        <p className="text-[11px] font-mono text-slate-500">
                                                            {row.training_code} · {row.category}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono text-slate-600">
                                                        {row.scheduled_date}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-center">
                                                        {row.is_mandatory ? 'Ya' : 'Tidak'}
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <span
                                                            className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusBadgeClass(row.completion_status)}`}
                                                        >
                                                            {row.completion_status}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                                        {row.score ?? '—'}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {/* Pagination Footer */}
                        {activePagination && activePagination.total > 0 && (
                            <div className="border-t border-slate-200 px-4 py-3 flex items-center justify-between text-xs text-slate-600">
                                <span>
                                    Halaman <strong className="font-mono">{activePagination.page}</strong>{' '}
                                    dari <strong className="font-mono">{activePagination.last_page}</strong>{' '}
                                    ({activePagination.total} data)
                                </span>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        disabled={activePagination.page <= 1}
                                        onClick={() =>
                                            visitHrd({ page: activePagination.page - 1 })
                                        }
                                        className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-medium hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                    >
                                        Sebelumnya
                                    </button>
                                    <button
                                        type="button"
                                        disabled={activePagination.page >= activePagination.last_page}
                                        onClick={() =>
                                            visitHrd({ page: activePagination.page + 1 })
                                        }
                                        className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-medium hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                    >
                                        Berikutnya
                                    </button>
                                </div>
                            </div>
                        )}
                    </div>
                </main>
            </div>

            {/* 7-Indicator Breakdown Modal */}
            {detail && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <div className="bg-white rounded-xl border border-slate-200 max-w-3xl w-full max-h-[90vh] overflow-y-auto shadow-xl">
                        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-4">
                            <div>
                                <h2 className="text-base font-semibold text-slate-900">
                                    Rincian 7 Indikator HRD — {detail.employee.full_name}
                                </h2>
                                <p className="text-xs text-slate-500 font-mono mt-0.5">
                                    {detail.employee.employee_code} ·{' '}
                                    {detail.employee.department_name}
                                    {detail.employee.position_name
                                        ? ` · ${detail.employee.position_name}`
                                        : ''}
                                    {detail.evaluation.profile_code
                                        ? ` · Profil ${detail.evaluation.profile_code}`
                                        : ''}
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => visitHrd({ page: filters.page, detail: null })}
                                className="rounded-lg border border-slate-300 px-2.5 py-1 text-xs font-medium text-slate-600 hover:bg-slate-100 cursor-pointer"
                            >
                                Tutup
                            </button>
                        </div>

                        <div className="p-5 space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-slate-50 border border-slate-200 p-4">
                                <div>
                                    <p className="text-[11px] uppercase tracking-wider text-slate-500">
                                        Status Penilaian ({filters.periodLabel})
                                    </p>
                                    <p className="text-sm font-semibold text-slate-900 mt-0.5">
                                        {detail.evaluation.status}
                                    </p>
                                    {detail.evaluation.metrics.alpha_score_cap_applied && (
                                        <p className="text-xs text-red-700 mt-1">
                                            Alpha Cap aktif ({detail.evaluation.metrics.unexcused_absent_days}x Alpha): skor awal{' '}
                                            <span className="font-mono">
                                                {detail.evaluation.metrics.uncapped_total_score}
                                            </span>{' '}
                                            dibatasi maksimal{' '}
                                            <span className="font-mono font-semibold">
                                                {detail.evaluation.metrics.alpha_score_cap}
                                            </span>
                                            .
                                        </p>
                                    )}
                                </div>
                                <div className="text-right">
                                    <p className="text-[11px] uppercase tracking-wider text-slate-500">
                                        Skor Total HRD
                                    </p>
                                    <p className="text-3xl font-bold font-mono tabular-nums text-indigo-700">
                                        {detail.evaluation.total_score ?? 'PENDING'}
                                    </p>
                                </div>
                            </div>

                            {detail.evaluation.missing_reasons.length > 0 && (
                                <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 space-y-1">
                                    {detail.evaluation.missing_reasons.map((reason) => (
                                        <p key={reason}>• {reason}</p>
                                    ))}
                                </div>
                            )}

                            <div className="overflow-x-auto border border-slate-200 rounded-lg">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-3 py-2">Indikator</th>
                                            <th className="px-3 py-2 text-right">Bobot</th>
                                            <th className="px-3 py-2 text-right">Skor</th>
                                            <th className="px-3 py-2 text-right">Kontribusi</th>
                                            <th className="px-3 py-2">Rincian Operasional</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {detail.evaluation.indicators.map((ind) => (
                                            <tr key={ind.code}>
                                                <td className="px-3 py-2.5">
                                                    <p className="font-semibold text-slate-900">
                                                        {ind.name}
                                                    </p>
                                                    <p className="text-[10px] font-mono text-slate-500">
                                                        {ind.code}
                                                    </p>
                                                </td>
                                                <td className="px-3 py-2.5 text-right font-mono tabular-nums text-slate-600">
                                                    {ind.weight_pct}%
                                                </td>
                                                <td className="px-3 py-2.5 text-right font-mono tabular-nums font-semibold text-slate-900">
                                                    {ind.score ?? '—'}
                                                </td>
                                                <td className="px-3 py-2.5 text-right font-mono tabular-nums text-indigo-700">
                                                    {ind.weighted_score ?? '—'}
                                                </td>
                                                <td className="px-3 py-2.5 text-slate-600">
                                                    {ind.detail}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {/* Fingerprint CSV Import Modal */}
            {showFpModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <div className="bg-white rounded-xl border border-slate-200 max-w-lg w-full shadow-xl">
                        <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                            <h2 className="text-sm font-semibold text-slate-900">
                                Impor Log Mesin Fingerprint (.csv)
                            </h2>
                            <button
                                type="button"
                                onClick={() => setShowFpModal(false)}
                                className="rounded-lg border border-slate-300 px-2.5 py-1 text-xs text-slate-600 hover:bg-slate-100 cursor-pointer"
                            >
                                Tutup
                            </button>
                        </div>

                        <form onSubmit={submitFingerprint} className="p-5 space-y-4">
                            <p className="text-xs text-slate-600">
                                Mendukung export mentah 3 kolom tanpa header (
                                <code className="font-mono">YYYY-MM-DD HH:MM:SS,MASUK|PULANG,PIN</code>
                                ), dedup 10 menit, shift Jumat 90m, lembur pagi/libur, dan 3 shift
                                Security.
                            </p>

                            <div>
                                <input
                                    type="file"
                                    accept=".csv,.txt"
                                    onChange={(e) => setFpFile(e.target.files?.[0] ?? null)}
                                    className="block w-full text-xs text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-slate-700 hover:file:bg-slate-200"
                                />
                                {errors.csv_file && (
                                    <p className="mt-1.5 text-xs text-red-600">{errors.csv_file}</p>
                                )}
                            </div>

                            {fingerprintReport && (
                                <div className="rounded-lg border border-emerald-200 bg-emerald-50/70 p-3 text-xs space-y-1">
                                    <p className="font-semibold text-emerald-900">
                                        Hasil Impor Terakhir ({fingerprintReport.date_from} s/d{' '}
                                        {fingerprintReport.date_to})
                                    </p>
                                    <p className="text-emerald-800 font-mono">
                                        Karyawan: {fingerprintReport.matched_employees} (Security:{' '}
                                        {fingerprintReport.security_employees}) · Disimpan:{' '}
                                        {fingerprintReport.imported}
                                    </p>
                                    <p className="text-emerald-800 font-mono">
                                        Hadir: {fingerprintReport.present_days} · Telat:{' '}
                                        {fingerprintReport.late_days} · Alpha:{' '}
                                        {fingerprintReport.absent_days} · Lembur Pagi/Libur:{' '}
                                        {fingerprintReport.morning_overtime_days}/
                                        {fingerprintReport.holiday_overtime_days}
                                    </p>
                                    {fingerprintReport.unmatched_pins.length > 0 && (
                                        <p className="text-amber-800">
                                            PIN tak cocok ({fingerprintReport.unmatched_pins.length}):{' '}
                                            {fingerprintReport.unmatched_pins.slice(0, 8).join(', ')}
                                        </p>
                                    )}
                                </div>
                            )}

                            <div className="flex justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    onClick={() => setShowFpModal(false)}
                                    className="rounded-lg border border-slate-300 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={!fpFile || fpBusy}
                                    className="rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50 cursor-pointer"
                                >
                                    {fpBusy ? 'Memproses...' : 'Jalankan Impor CSV'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Daily Absence Excel (.xlsx) Dry-Run Reconciliation Modal */}
            {showExcelModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <div className="bg-white rounded-xl border border-slate-200 max-w-3xl w-full max-h-[90vh] overflow-y-auto shadow-xl">
                        <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                            <div>
                                <h2 className="text-sm font-semibold text-slate-900">
                                    Impor &amp; Rekonsiliasi Rekap Absen Harian (.xlsx)
                                </h2>
                                <p className="text-[11px] text-slate-500">
                                    Dry-Run terlebih dahulu untuk meninjau reklasifikasi SAKIT Nx &amp;
                                    konflik fingerprint (Rule A1).
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShowExcelModal(false)}
                                className="rounded-lg border border-slate-300 px-2.5 py-1 text-xs text-slate-600 hover:bg-slate-100 cursor-pointer"
                            >
                                Tutup
                            </button>
                        </div>

                        <div className="p-5 space-y-4">
                            <form onSubmit={submitAbsencePreview} className="space-y-3">
                                <input
                                    type="file"
                                    accept=".xlsx,.xls"
                                    onChange={(e) => setExcelFile(e.target.files?.[0] ?? null)}
                                    className="block w-full text-xs text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-indigo-700 hover:file:bg-indigo-100"
                                />
                                {errors.absence_excel_file && (
                                    <p className="text-xs text-red-600">
                                        {errors.absence_excel_file}
                                    </p>
                                )}

                                <label className="flex items-center gap-2 text-xs text-slate-700">
                                    <input
                                        type="checkbox"
                                        checked={excelFilterMonth}
                                        onChange={(e) => setExcelFilterMonth(e.target.checked)}
                                        className="rounded border-slate-300"
                                    />
                                    <span>
                                        Filter hanya sheet bulan terpilih (
                                        <strong className="font-mono">{filters.month}</strong>)
                                    </span>
                                </label>

                                <div className="flex flex-wrap items-center gap-2">
                                    <button
                                        type="submit"
                                        disabled={!excelFile || excelBusy}
                                        className="rounded-lg border border-indigo-600 bg-white px-3.5 py-2 text-xs font-semibold text-indigo-700 hover:bg-indigo-50 disabled:opacity-50 cursor-pointer"
                                    >
                                        {excelBusy ? 'Menganalisis...' : '1. Analisis & Preview (Dry-Run)'}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={submitAbsenceImport}
                                        disabled={!excelFile || excelBusy}
                                        className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
                                    >
                                        {excelBusy ? 'Menyimpan...' : '2. Konfirmasi & Jalankan Impor'}
                                    </button>
                                </div>
                            </form>

                            {(absencePreview || absenceImportReport) && (() => {
                                const rep = absencePreview ?? absenceImportReport!;
                                return (
                                    <div className="space-y-3 border-t border-slate-200 pt-4 text-xs">
                                        <div className="flex items-center justify-between">
                                            <span className="font-semibold text-slate-900">
                                                {rep.dry_run
                                                    ? 'Hasil Dry-Run Preview (Belum Ditulis ke DB)'
                                                    : 'Hasil Impor Tersimpan'}
                                                {' — '}
                                                {rep.filename}
                                            </span>
                                            <span className="font-mono text-[11px] text-slate-500">
                                                {rep.processed_sheets.length}/
                                                {rep.total_date_sheets_found} sheet ({rep.date_from}{' '}
                                                s/d {rep.date_to})
                                            </span>
                                        </div>

                                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 font-mono">
                                            <div className="rounded-lg bg-slate-50 border border-slate-200 p-2.5">
                                                <p className="text-[10px] text-slate-500">BARIS COCOK</p>
                                                <p className="text-base font-semibold">
                                                    {rep.matched_rows} / {rep.total_rows_parsed}
                                                </p>
                                            </div>
                                            <div className="rounded-lg bg-red-50 border border-red-200 p-2.5">
                                                <p className="text-[10px] text-red-700">ALPA / SAKIT / CUTI</p>
                                                <p className="text-sm font-semibold text-red-900">
                                                    {rep.counts_by_block.ALPA ?? 0} /{' '}
                                                    {rep.counts_by_block.SAKIT ?? 0} /{' '}
                                                    {rep.counts_by_block.CUTI_IZIN ?? 0}
                                                </p>
                                            </div>
                                            <div className="rounded-lg bg-sky-50 border border-sky-200 p-2.5">
                                                <p className="text-[10px] text-sky-700">
                                                    RETROAKTIF SAKIT Nx
                                                </p>
                                                <p className="text-base font-semibold text-sky-900">
                                                    {rep.retroactive_reclassifications_count} hari
                                                </p>
                                            </div>
                                            <div className="rounded-lg bg-amber-50 border border-amber-200 p-2.5">
                                                <p className="text-[10px] text-amber-700">
                                                    KONFLIK FINGERPRINT
                                                </p>
                                                <p className="text-base font-semibold text-amber-900">
                                                    {rep.conflicts_count} (dipertahankan)
                                                </p>
                                            </div>
                                        </div>

                                        {rep.retroactive_reclassifications.length > 0 && (
                                            <div className="rounded-lg border border-sky-200 overflow-hidden">
                                                <div className="bg-sky-50 px-3 py-2 font-semibold text-sky-900">
                                                    Reklasifikasi Otomatis ALPA → Sakit (SAKIT 2x/3x+):{' '}
                                                    {rep.retroactive_reclassifications_count} hari
                                                </div>
                                                <div className="max-h-40 overflow-y-auto">
                                                    <table className="w-full text-left text-[11px]">
                                                        <thead className="bg-slate-50 border-b border-slate-200 text-slate-500">
                                                            <tr>
                                                                <th className="px-2.5 py-1.5">NIK &amp; Nama</th>
                                                                <th className="px-2.5 py-1.5">Tgl Diubah</th>
                                                                <th className="px-2.5 py-1.5">Sumber</th>
                                                                <th className="px-2.5 py-1.5">Diagnosa</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody className="divide-y divide-slate-100">
                                                            {rep.retroactive_reclassifications.map(
                                                                (r, i) => (
                                                                    <tr key={`${r.employee_code}-${r.date}-${i}`}>
                                                                        <td className="px-2.5 py-1.5">
                                                                            <span className="font-mono font-semibold">
                                                                                {r.employee_code}
                                                                            </span>{' '}
                                                                            {r.employee_name}
                                                                        </td>
                                                                        <td className="px-2.5 py-1.5 font-mono">
                                                                            {r.date}
                                                                        </td>
                                                                        <td className="px-2.5 py-1.5 font-mono text-sky-700">
                                                                            {r.source_date} ({r.streak_label})
                                                                        </td>
                                                                        <td className="px-2.5 py-1.5 text-slate-600">
                                                                            {r.diagnosis || '—'}
                                                                        </td>
                                                                    </tr>
                                                                ),
                                                            )}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        )}

                                        {rep.conflicts.length > 0 && (
                                            <div className="rounded-lg border border-amber-200 overflow-hidden">
                                                <div className="bg-amber-50 px-3 py-2 font-semibold text-amber-900">
                                                    Konflik Fingerprint Dipertahankan (Rule A1):{' '}
                                                    {rep.conflicts_count} kasus
                                                </div>
                                                <div className="max-h-36 overflow-y-auto">
                                                    <table className="w-full text-left text-[11px]">
                                                        <thead className="bg-slate-50 border-b border-slate-200 text-slate-500">
                                                            <tr>
                                                                <th className="px-2.5 py-1.5">NIK &amp; Nama</th>
                                                                <th className="px-2.5 py-1.5">Tanggal</th>
                                                                <th className="px-2.5 py-1.5">Excel</th>
                                                                <th className="px-2.5 py-1.5">DB Fingerprint</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody className="divide-y divide-slate-100">
                                                            {rep.conflicts.map((c, i) => (
                                                                <tr key={`${c.employee_code}-${c.date}-${i}`}>
                                                                    <td className="px-2.5 py-1.5">
                                                                        <span className="font-mono font-semibold">
                                                                            {c.employee_code}
                                                                        </span>{' '}
                                                                        {c.employee_name}
                                                                    </td>
                                                                    <td className="px-2.5 py-1.5 font-mono">
                                                                        {c.date}
                                                                    </td>
                                                                    <td className="px-2.5 py-1.5">
                                                                        {c.excel_block}
                                                                    </td>
                                                                    <td className="px-2.5 py-1.5 font-mono text-emerald-700">
                                                                        {c.db_status_label} (
                                                                        {c.clock_in ?? '--:--'}–
                                                                        {c.clock_out ?? '--:--'})
                                                                    </td>
                                                                </tr>
                                                            ))}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        )}

                                        {rep.unmatched_niks.length > 0 && (
                                            <div className="rounded-lg border border-red-200 bg-red-50 p-2.5 text-red-800">
                                                NIK tidak ditemukan di Master Karyawan (
                                                {rep.unmatched_niks.length}):{' '}
                                                <span className="font-mono">
                                                    {rep.unmatched_niks.join(', ')}
                                                </span>
                                            </div>
                                        )}
                                    </div>
                                );
                            })()}
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}
