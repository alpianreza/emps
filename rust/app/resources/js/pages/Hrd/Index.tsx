import { Head, router, usePage } from '@inertiajs/react';
import { Search, Trash2, X } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';
import AppHeader, { type SharedUser } from '../../components/AppHeader';
import CircularProgressOverlay from '../../components/CircularProgressOverlay';
import ConfirmDeleteModal, { type DeleteTarget } from '../../components/ConfirmDeleteModal';
import EmployeePicker from '../../components/EmployeePicker';
import InfoTooltip from '../../components/InfoTooltip';
import Modal from '../../components/Modal';
import { formatDateId, todayIsoLocal } from '../../lib/dateFormat';
import { useImportProgress } from '../../lib/useImportProgress';
import { useLiveSearch } from '../../lib/useLiveSearch';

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
    certification_trainings_total?: number;
    certification_trainings_completed?: number;
    routine_trainings_total?: number;
    routine_trainings_completed?: number;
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
    has_document?: boolean;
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
    has_document?: boolean;
    emp_sp_summary?: string;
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
    category_label?: string;
    training_tier: string;
    training_tier_label?: string;
    scheduled_date: string;
    completed_date: string | null;
    is_mandatory: boolean;
    completion_status: string;
    completion_status_label?: string;
    score: string | null;
    notes?: string | null;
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

interface EmployeeDetailLogs {
    attendance: AttendanceLogRow[];
    leaves: LeaveRow[];
    disciplinary: DisciplinaryRow[];
    training: TrainingRow[];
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
    trainingCategories?: Array<{ value: string; label: string }>;
    scores: Paginated<ScoreRow> | null;
    attendance: Paginated<AttendanceLogRow> | null;
    leaves: Paginated<LeaveRow> | null;
    disciplinary: Paginated<DisciplinaryRow> | null;
    training: Paginated<TrainingRow> | null;
    detail: ScoreRow | null;
    detailLogs?: EmployeeDetailLogs | null;
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TABS = [
    { id: 'scores', label: 'Skor Indikator HRD' },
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

const TODAY = todayIsoLocal();

const LEAVE_TYPE_OPTIONS = [
    { value: 'annual', label: 'Cuti Tahunan' },
    { value: 'sick_doctor', label: 'Sakit (Surat Dokter)' },
    { value: 'maternity', label: 'Cuti Melahirkan' },
    { value: 'paternity', label: 'Izin Istri Melahirkan' },
    { value: 'official_duty', label: 'Tugas / Dinas Resmi' },
    { value: 'bereavement', label: 'Izin Duka Keluarga' },
    { value: 'unpaid', label: 'Izin Tidak Dibayar (Resmi)' },
    { value: 'other', label: 'Izin Resmi Lainnya' },
];

const LETTER_TYPE_OPTIONS = [
    { value: 'coaching', label: 'Teguran Lisan / Coaching (-5)' },
    { value: 'sp1', label: 'Surat Peringatan 1 (SP 1) (-15)' },
    { value: 'sp2', label: 'Surat Peringatan 2 (SP 2) (-30)' },
    { value: 'sp3', label: 'Surat Peringatan 3 (SP 3) (-50)' },
    { value: 'regulation_violation', label: 'Pelanggaran Peraturan Perusahaan' },
    { value: 'suspension', label: 'Skorsing Resmi (-60)' },
];

const TRAINING_TIER_OPTIONS = [
    {
        value: 'certification',
        label: 'Sertifikasi / Berpenilaian (Post-Test) — Nilai Tinggi',
        short: 'Sertifikasi (Tinggi)',
        desc: 'Ada ujian / post-test atau sertifikat resmi. Nilai maks. 100 (memakai skor post-test aktual) · Bobot 3×.',
    },
    {
        value: 'mandatory',
        label: 'Training / Drill Wajib — Nilai Sedang',
        short: 'Wajib / Drill (Sedang)',
        desc: 'Drill K3 / APAR / Evakuasi atau pelatihan wajib SOP perusahaan. Nilai 80 saat lulus · Bobot 2×.',
    },
    {
        value: 'routine',
        label: 'Training Rutin Perusahaan — Nilai Kecil',
        short: 'Rutin (Kecil)',
        desc: 'Briefing / refresher / pelatihan rutin internal tanpa sertifikasi. Nilai 60 saat selesai · Bobot 1×.',
    },
] as const;

const TRAINING_CATEGORY_OPTIONS = [
    { value: 'hrd', label: 'Orientasi & HRD' },
    { value: 'sop', label: 'SOP Operasional' },
    { value: 'hse', label: 'Keselamatan Kerja (K3 / HSE)' },
    { value: 'technical', label: 'Teknis & Mesin Garmen' },
    { value: 'five_s', label: 'Budaya Kerja 5R' },
];

const TRAINING_STATUS_OPTIONS = [
    { value: 'completed', label: 'Selesai (Lulus)' },
    { value: 'assigned', label: 'Ditugaskan' },
    { value: 'in_progress', label: 'Sedang Berlangsung' },
    { value: 'failed', label: 'Tidak Lulus / Tidak Hadir' },
    { value: 'excused', label: 'Dibebaskan (Resmi)' },
];

function tierBadgeClass(tier: string): string {
    switch (tier) {
        case 'certification':
            return 'bg-[#EEF4FC] text-[#1E4D8C] ring-[#1E4D8C]/25';
        case 'mandatory':
            return 'bg-amber-50 text-amber-800 ring-amber-600/25';
        default:
            return 'bg-slate-100 text-slate-700 ring-slate-500/20';
    }
}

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
    trainingCategories = [],
    scores,
    attendance,
    leaves,
    disciplinary,
    training,
    detail,
    detailLogs = null,
}: PageProps) {
    const categoryOptions =
        trainingCategories.length > 0 ? trainingCategories : TRAINING_CATEGORY_OPTIONS;
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;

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
    const [detailTab, setDetailTab] = useState<
        'indicators' | 'attendance' | 'leaves' | 'disciplinary' | 'training'
    >('indicators');

    useEffect(() => {
        setDetailTab('indicators');
    }, [detail?.employee.id]);

    useLiveSearch(searchInput, filters.search, (next) => {
        visitHrd({ search: next, page: 1 }, { replace: true });
    });
    const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);
    const [showFpModal, setShowFpModal] = useState(false);
    const [fpFile, setFpFile] = useState<File | null>(null);
    const [fpFileKey, setFpFileKey] = useState(0);
    const [fpBusy, setFpBusy] = useState(false);
    const [fpConfirmOverwrite, setFpConfirmOverwrite] = useState(false);

    const [showExcelModal, setShowExcelModal] = useState(false);
    const [excelFile, setExcelFile] = useState<File | null>(null);
    const [excelFileKey, setExcelFileKey] = useState(0);
    const [excelFilterMonth, setExcelFilterMonth] = useState(true);
    const [excelBusy, setExcelBusy] = useState(false);
    const [excelConfirmOverwrite, setExcelConfirmOverwrite] = useState(false);
    const importProg = useImportProgress();
    const [scheduleConfirmOverwrite, setScheduleConfirmOverwrite] = useState(false);
    const [attendanceConfirmOverwrite, setAttendanceConfirmOverwrite] = useState(false);

    function closeFpModal() {
        setShowFpModal(false);
        setFpFile(null);
        setFpConfirmOverwrite(false);
        setFpFileKey((k) => k + 1);
    }

    function closeExcelModal() {
        setShowExcelModal(false);
        setExcelFile(null);
        setExcelConfirmOverwrite(false);
        setExcelFileKey((k) => k + 1);
    }

    function closeScheduleModal() {
        setShowScheduleModal(false);
        setScheduleConfirmOverwrite(false);
    }

    function closeAttendanceModal() {
        setShowAttendanceModal(false);
        setAttendanceConfirmOverwrite(false);
    }

    // Modal 1: Generate Monthly Schedules
    const [showScheduleModal, setShowScheduleModal] = useState(false);
    const [schedForm, setSchedForm] = useState({
        shift_code: 'SHIFT-1',
        scheduled_start: '07:30',
        scheduled_end: '16:30',
        break_minutes: '60',
        include_saturday: false,
    });

    // Modal 2: Record Single Attendance
    const [showAttendanceModal, setShowAttendanceModal] = useState(false);
    const [attEmpId, setAttEmpId] = useState<number | null>(null);
    const [attEmpLabel, setAttEmpLabel] = useState<string | null>(null);
    const [attForm, setAttForm] = useState({
        attendance_date: `${filters.month}-01`,
        status: '',
        clock_in: '07:25',
        clock_out: '16:30',
        notes: '',
    });

    // Modal 3: Leave Record
    const [showLeaveModal, setShowLeaveModal] = useState(false);
    const [leaveEmpId, setLeaveEmpId] = useState<number | null>(null);
    const [leaveEmpLabel, setLeaveEmpLabel] = useState<string | null>(null);
    const [leaveForm, setLeaveForm] = useState({
        leave_type: 'annual',
        start_date: TODAY,
        end_date: TODAY,
        reason: '',
        auto_approve: true,
    });
    const [leaveDoc, setLeaveDoc] = useState<File | null>(null);

    // Modal 4: Issue Official SP
    const [showDiscModal, setShowDiscModal] = useState(false);
    const [discEmpId, setDiscEmpId] = useState<number | null>(null);
    const [discEmpLabel, setDiscEmpLabel] = useState<string | null>(null);
    const [discForm, setDiscForm] = useState({
        letter_type: 'sp1',
        letter_number: '',
        issued_date: TODAY,
        valid_until: '',
        violation_category: '',
        description: '',
    });
    const [discDoc, setDiscDoc] = useState<File | null>(null);

    // Modal 5: Revoke SP
    const [revokeTarget, setRevokeTarget] = useState<DisciplinaryRow | null>(null);
    const [revokeReason, setRevokeReason] = useState('');

    // Modal 6: 3-Tier Training Record (Create / Edit)
    const [showTrainingModal, setShowTrainingModal] = useState(false);
    const [editingTrainingId, setEditingTrainingId] = useState<number | null>(null);
    const [trnEmpId, setTrnEmpId] = useState<number | null>(null);
    const [trnEmpLabel, setTrnEmpLabel] = useState<string | null>(null);
    const [trnForm, setTrnForm] = useState({
        training_code: '',
        training_name: '',
        category: 'sop',
        custom_category: '',
        training_tier: 'certification',
        scheduled_date: `${filters.month}-10`,
        completed_date: '',
        completion_status: 'completed',
        score: '',
        notes: '',
    });

    function openNewTrainingModal() {
        setEditingTrainingId(null);
        setTrnEmpId(null);
        setTrnEmpLabel(null);
        setTrnForm({
            training_code: '',
            training_name: '',
            category: categoryOptions[0]?.value ?? 'sop',
            custom_category: '',
            training_tier: 'certification',
            scheduled_date: `${filters.month}-10`,
            completed_date: '',
            completion_status: 'completed',
            score: '',
            notes: '',
        });
        setShowTrainingModal(true);
    }

    function openEditTrainingModal(row: TrainingRow) {
        setEditingTrainingId(row.id);
        setTrnEmpId(row.employee_id);
        setTrnEmpLabel(`${row.full_name} (${row.employee_code} · ${row.department_name})`);
        const isKnownCat = categoryOptions.some((c) => c.value === row.category);
        setTrnForm({
            training_code: row.training_code,
            training_name: row.training_name,
            category: isKnownCat ? row.category : '__custom__',
            custom_category: isKnownCat ? '' : row.category_label ?? row.category,
            training_tier: row.training_tier || (row.is_mandatory ? 'mandatory' : 'routine'),
            scheduled_date: row.scheduled_date,
            completed_date: row.completed_date ?? '',
            completion_status: row.completion_status,
            score: row.score ?? '',
            notes: row.notes ?? '',
        });
        setShowTrainingModal(true);
    }

    function submitGenerateSchedules(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/hrd/schedules/generate',
            {
                month: filters.month,
                shift_code: schedForm.shift_code,
                scheduled_start: schedForm.scheduled_start,
                scheduled_end: schedForm.scheduled_end,
                break_minutes: Number(schedForm.break_minutes),
                include_saturday: schedForm.include_saturday,
                department_id: filters.departmentId,
                confirm_overwrite: scheduleConfirmOverwrite,
            },
            { preserveScroll: true, onSuccess: closeScheduleModal },
        );
    }

    function submitAttendance(e: FormEvent) {
        e.preventDefault();
        if (!attEmpId) return;
        router.post(
            '/hrd/attendance',
            {
                employee_id: attEmpId,
                attendance_date: attForm.attendance_date,
                status: attForm.status || null,
                clock_in: attForm.clock_in || null,
                clock_out: attForm.clock_out || null,
                notes: attForm.notes || null,
                confirm_overwrite: attendanceConfirmOverwrite,
            },
            { preserveScroll: true, onSuccess: closeAttendanceModal },
        );
    }

    function submitLeave(e: FormEvent) {
        e.preventDefault();
        if (!leaveEmpId) return;
        const fd = new FormData();
        fd.append('employee_id', String(leaveEmpId));
        fd.append('leave_type', leaveForm.leave_type);
        fd.append('start_date', leaveForm.start_date);
        fd.append('end_date', leaveForm.end_date);
        fd.append('reason', leaveForm.reason);
        fd.append('auto_approve', leaveForm.auto_approve ? '1' : '0');
        if (leaveDoc) fd.append('document', leaveDoc);
        router.post('/hrd/leaves', fd, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setShowLeaveModal(false);
                setLeaveForm((p) => ({ ...p, reason: '' }));
                setLeaveDoc(null);
            },
        });
    }

    function decideLeave(id: number, decision: 'approved' | 'rejected') {
        router.post(
            `/hrd/leaves/${id}/decide`,
            { decision },
            { preserveScroll: true },
        );
    }

    function submitDisciplinary(e: FormEvent) {
        e.preventDefault();
        if (!discEmpId) return;
        const fd = new FormData();
        fd.append('employee_id', String(discEmpId));
        fd.append('letter_type', discForm.letter_type);
        fd.append('letter_number', discForm.letter_number);
        fd.append('issued_date', discForm.issued_date);
        if (discForm.valid_until) fd.append('valid_until', discForm.valid_until);
        fd.append('violation_category', discForm.violation_category);
        fd.append('description', discForm.description);
        if (discDoc) fd.append('document', discDoc);
        router.post('/hrd/disciplinary', fd, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setShowDiscModal(false);
                setDiscForm((p) => ({
                    ...p,
                    letter_number: '',
                    violation_category: '',
                    description: '',
                }));
                setDiscDoc(null);
            },
        });
    }

    function submitRevoke(e: FormEvent) {
        e.preventDefault();
        if (!revokeTarget) return;
        router.post(
            `/hrd/disciplinary/${revokeTarget.id}/revoke`,
            { reason: revokeReason },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setRevokeTarget(null);
                    setRevokeReason('');
                },
            },
        );
    }

    function submitTraining(e: FormEvent) {
        e.preventDefault();
        if (!trnEmpId) return;
        router.post(
            '/hrd/trainings',
            {
                id: editingTrainingId,
                employee_id: trnEmpId,
                training_code: trnForm.training_code,
                training_name: trnForm.training_name,
                category: trnForm.category,
                custom_category:
                    trnForm.category === '__custom__' ? trnForm.custom_category : null,
                training_tier: trnForm.training_tier,
                scheduled_date: trnForm.scheduled_date,
                completed_date: trnForm.completed_date || null,
                is_mandatory: trnForm.training_tier !== 'routine',
                completion_status: trnForm.completion_status,
                score: trnForm.score.trim() !== '' ? trnForm.score : null,
                notes: trnForm.notes || null,
            },
            { preserveScroll: true, onSuccess: () => setShowTrainingModal(false) },
        );
    }

    function visitHrd(
        overrides: Record<string, string | number | null | undefined>,
        options?: { replace?: boolean },
    ) {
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

        router.get('/hrd', merged, {
            preserveState: true,
            preserveScroll: true,
            replace: options?.replace ?? false,
        });
    }

    function submitFingerprint(e: React.FormEvent) {
        e.preventDefault();
        if (!fpFile || fpBusy) return;
        setFpBusy(true);
        const progressKey = importProg.start(
            'Mengimpor Log Fingerprint (.csv)',
            `Mengunggah ${fpFile.name}...`,
        );
        router.post(
            '/hrd/import-fingerprint',
            { csv_file: fpFile, progress_key: progressKey, confirm_overwrite: fpConfirmOverwrite },
            {
                forceFormData: true,
                preserveState: true,
                preserveScroll: true,
                onProgress: importProg.onUploadProgress,
                onFinish: () => {
                    setFpBusy(false);
                    importProg.finish();
                },
                onSuccess: () => {
                    setFpFile(null);
                    setFpConfirmOverwrite(false);
                    setFpFileKey((k) => k + 1);
                },
            },
        );
    }

    function submitAbsencePreview(e: React.FormEvent) {
        e.preventDefault();
        if (!excelFile || excelBusy) return;
        setExcelBusy(true);
        const progressKey = importProg.start(
            'Memindai Pratinjau Rekap Absensi',
            `Membaca ${excelFile.name}...`,
        );
        router.post(
            '/hrd/import-absence-excel/preview',
            {
                absence_excel_file: excelFile,
                filter_month: excelFilterMonth ? filters.month : '',
                progress_key: progressKey,
            },
            {
                forceFormData: true,
                preserveState: true,
                preserveScroll: true,
                onProgress: importProg.onUploadProgress,
                onFinish: () => {
                    setExcelBusy(false);
                    importProg.finish();
                },
            },
        );
    }

    function submitAbsenceImport() {
        if (!excelFile || excelBusy) return;
        setExcelBusy(true);
        const progressKey = importProg.start(
            'Mengimpor Rekonsiliasi Absensi Excel',
            `Menyimpan data dari ${excelFile.name}...`,
        );
        router.post(
            '/hrd/import-absence-excel',
            {
                absence_excel_file: excelFile,
                filter_month: excelFilterMonth ? filters.month : '',
                progress_key: progressKey,
                confirm_overwrite: excelConfirmOverwrite,
            },
            {
                forceFormData: true,
                preserveState: true,
                preserveScroll: true,
                onProgress: importProg.onUploadProgress,
                onFinish: () => {
                    setExcelBusy(false);
                    importProg.finish();
                },
                onSuccess: () => {
                    setExcelFile(null);
                    setExcelConfirmOverwrite(false);
                    setExcelFileKey((k) => k + 1);
                },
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
            <div className="min-h-screen bg-[#F6F7F9] text-slate-900">
                <AppHeader active="hrd" />

                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-xl font-semibold tracking-[-0.015em] text-slate-900">
                                Penilaian HRD
                            </h1>
                            <span className="rounded-md border border-slate-200 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-600">
                                {filters.periodLabel}
                            </span>
                            <InfoTooltip text="Dihitung otomatis dari 5 indikator: Kehadiran (40%), Ketepatan Waktu (20%), Catatan Disiplin SP (20%), Kepatuhan Jam Kerja (10%), dan Pelatihan sebagai nilai tambahan (10%, nilai 0 bila belum pernah ikut pelatihan)." />
                        </div>

                        {canManage && (
                            <div className="flex flex-wrap items-center gap-1.5">
                                <button
                                    type="button"
                                    onClick={() => setShowScheduleModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    Buat Jadwal Kerja
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setShowAttendanceModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    + Absensi
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setShowLeaveModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    + Cuti / Sakit
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setShowDiscModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    + Terbitkan SP
                                </button>
                                <button
                                    type="button"
                                    onClick={openNewTrainingModal}
                                    className="rounded-lg border border-[#C7DCF5] bg-[#EEF4FC] px-2.5 py-1.5 text-xs font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                                >
                                    + Pelatihan
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setShowFpModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    Impor Fingerprint CSV
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setShowExcelModal(true)}
                                    className="rounded-lg bg-[#1E4D8C] px-3 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                                >
                                    Impor Rekap Absen (.xlsx)
                                </button>
                            </div>
                        )}
                    </div>

                    {Object.keys(errors).length > 0 && (
                        <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-800 space-y-0.5">
                            {Object.entries(errors).map(([k, v]) => (
                                <p key={k}>
                                    <span className="font-mono font-semibold">{k}</span>: {v}
                                </p>
                            ))}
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
                                <div className="relative flex items-center">
                                    <Search
                                        className="pointer-events-none absolute left-2.5 h-3.5 w-3.5 text-slate-400"
                                        aria-hidden="true"
                                    />
                                    <input
                                        type="text"
                                        value={searchInput}
                                        onChange={(e) => setSearchInput(e.target.value)}
                                        placeholder="Cari Nama / NIK Karyawan..."
                                        className="rounded-lg border border-slate-300 bg-white pl-8 pr-7 py-1.5 text-xs w-56 focus:border-[#1E4D8C] focus:outline-none focus:ring-1 focus:ring-[#1E4D8C]"
                                    />
                                    {searchInput && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSearchInput('');
                                                visitHrd({ search: '', page: 1 }, { replace: true });
                                            }}
                                            aria-label="Hapus pencarian"
                                            className="absolute right-2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                        >
                                            <X className="h-3.5 w-3.5" />
                                        </button>
                                    )}
                                </div>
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
                                                <tr
                                                    key={employee.id}
                                                    onClick={() =>
                                                        visitHrd({
                                                            page: filters.page,
                                                            detail: employee.id,
                                                        })
                                                    }
                                                    className="group cursor-pointer hover:bg-[#EEF4FC]/60 transition-colors"
                                                >
                                                    <td className="px-4 py-3">
                                                        <p className="font-semibold text-slate-900 group-hover:text-[#1E4D8C] group-hover:underline">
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
                                                            onClick={(e) => {
                                                                e.stopPropagation();
                                                                visitHrd({
                                                                    page: filters.page,
                                                                    detail: employee.id,
                                                                });
                                                            }}
                                                            className="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                                                        >
                                                            Rincian &amp; Log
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
                                            {canManage && (
                                                <th className="px-4 py-3 text-right">Aksi</th>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {attendance.rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={canManage ? 8 : 7}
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
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                visitHrd({
                                                                    page: filters.page,
                                                                    detail: row.employee_id,
                                                                })
                                                            }
                                                            className="text-left group cursor-pointer"
                                                        >
                                                            <p className="font-semibold text-slate-900 group-hover:text-[#1E4D8C] group-hover:underline">
                                                                {row.full_name}
                                                            </p>
                                                            <p className="text-[11px] font-mono text-slate-500">
                                                                {row.employee_code}
                                                            </p>
                                                        </button>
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
                                                    {canManage && (
                                                        <td className="px-4 py-2.5 text-right">
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setDeleteTarget({
                                                                        url: `/hrd/attendance/${row.id}/delete`,
                                                                        title: 'Hapus Log Absensi',
                                                                        description: `Hapus absensi ${row.full_name} (${row.employee_code}) tanggal ${row.attendance_date} (${row.status_label})?`,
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
                                            <th className="px-4 py-3 text-right">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {leaves.rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={8}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Belum ada data cuti atau sakit resmi.
                                                </td>
                                            </tr>
                                        ) : (
                                            leaves.rows.map((row) => (
                                                <tr key={row.id} className="hover:bg-slate-50/80">
                                                    <td className="px-4 py-2.5">
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                visitHrd({
                                                                    page: filters.page,
                                                                    detail: row.employee_id,
                                                                })
                                                            }
                                                            className="text-left group cursor-pointer"
                                                        >
                                                            <p className="font-semibold text-slate-900 group-hover:text-[#1E4D8C] group-hover:underline">
                                                                {row.full_name}
                                                            </p>
                                                            <p className="text-[11px] font-mono text-slate-500">
                                                                {row.employee_code}
                                                            </p>
                                                        </button>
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
                                                    <td className="px-4 py-2.5 text-right space-x-1.5 whitespace-nowrap">
                                                        {row.has_document && (
                                                            <a
                                                                href={`/hrd/leaves/${row.id}/document`}
                                                                className="text-[#1E4D8C] hover:underline font-medium"
                                                            >
                                                                Lampiran
                                                            </a>
                                                        )}
                                                        {canManage && row.approval_status === 'pending' && (
                                                            <>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => decideLeave(row.id, 'approved')}
                                                                    className="rounded border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700 hover:bg-emerald-100 cursor-pointer"
                                                                >
                                                                    Setujui
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => decideLeave(row.id, 'rejected')}
                                                                    className="rounded border border-red-300 bg-red-50 px-2 py-0.5 text-[11px] font-medium text-red-700 hover:bg-red-100 cursor-pointer"
                                                                >
                                                                    Tolak
                                                                </button>
                                                            </>
                                                        )}
                                                        {canManage && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setDeleteTarget({
                                                                        url: `/hrd/leaves/${row.id}/delete`,
                                                                        title: 'Hapus Data Izin/Cuti/Sakit',
                                                                        description: `Hapus data ${row.leave_type_label} milik ${row.full_name} (${row.start_date} s/d ${row.end_date})?`,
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
                                            <th className="px-4 py-3 text-right">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {disciplinary.rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={6}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Tidak ada catatan surat peringatan (SP).
                                                </td>
                                            </tr>
                                        ) : (
                                            disciplinary.rows.map((row) => (
                                                <tr key={row.id} className="hover:bg-slate-50/80">
                                                    <td className="px-4 py-2.5">
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                visitHrd({
                                                                    page: filters.page,
                                                                    detail: row.employee_id,
                                                                })
                                                            }
                                                            className="text-left group cursor-pointer"
                                                        >
                                                            <p className="font-semibold text-slate-900 group-hover:text-[#1E4D8C] group-hover:underline">
                                                                {row.full_name}
                                                            </p>
                                                            <p className="text-[11px] font-mono text-slate-500">
                                                                {row.employee_code} ·{' '}
                                                                {row.department_name}
                                                            </p>
                                                        </button>
                                                        {row.emp_sp_summary && (
                                                            <p className="mt-0.5 text-[10px] font-semibold text-amber-800">
                                                                Total SP semasa kerja: {row.emp_sp_summary}
                                                            </p>
                                                        )}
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
                                                    <td className="px-4 py-2.5 text-right space-x-1.5 whitespace-nowrap">
                                                        {row.has_document && (
                                                            <a
                                                                href={`/hrd/disciplinary/${row.id}/document`}
                                                                className="text-[#1E4D8C] hover:underline font-medium"
                                                            >
                                                                Scan SP
                                                            </a>
                                                        )}
                                                        {canManage && row.status === 'active' && (
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    setRevokeTarget(row);
                                                                    setRevokeReason('');
                                                                }}
                                                                className="rounded border border-amber-300 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 hover:bg-amber-100 cursor-pointer"
                                                            >
                                                                Cabut SP
                                                            </button>
                                                        )}
                                                        {canManage && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setDeleteTarget({
                                                                        url: `/hrd/disciplinary/${row.id}/delete`,
                                                                        title: 'Hapus Surat Peringatan (SP)',
                                                                        description: `Hapus ${row.letter_type_label} (${row.letter_number}) milik ${row.full_name}?`,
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
                        )}

                        {/* Tab 5: Training (3-Tier Weighted, Lifetime Validity) */}
                        {filters.tab === 'training' && training && (
                            <div className="space-y-2">
                                <div className="border-b border-[#D8E5F8] bg-[#EEF4FC]/70 px-4 py-2 text-[11px] text-[#1E4D8C]">
                                    <strong>Berlaku Selamanya:</strong> Sertifikat &amp; riwayat pelatihan yang sudah diikuti tetap tercatat dan terus dihitung pada bulan-bulan berikutnya sepanjang masa kerja.
                                </div>
                                <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Karyawan</th>
                                            <th className="px-4 py-3">Pelatihan</th>
                                            <th className="px-4 py-3">Tingkat (Nilai)</th>
                                            <th className="px-4 py-3">Jadwal</th>
                                            <th className="px-4 py-3">Status</th>
                                            <th className="px-4 py-3 text-right">Post-Test</th>
                                            <th className="px-4 py-3 text-right">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {training.rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={7}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Belum ada catatan pelatihan.
                                                </td>
                                            </tr>
                                        ) : (
                                            training.rows.map((row) => (
                                                <tr key={row.id} className="hover:bg-slate-50/80">
                                                    <td className="px-4 py-2.5">
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                visitHrd({
                                                                    page: filters.page,
                                                                    detail: row.employee_id,
                                                                })
                                                            }
                                                            className="text-left group cursor-pointer"
                                                        >
                                                            <p className="font-semibold text-slate-900 group-hover:text-[#1E4D8C] group-hover:underline">
                                                                {row.full_name}
                                                            </p>
                                                            <p className="text-[11px] font-mono text-slate-500">
                                                                {row.employee_code} ·{' '}
                                                                {row.department_name}
                                                            </p>
                                                        </button>
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <p className="font-semibold text-slate-900">
                                                            {row.training_name}
                                                        </p>
                                                        <p className="text-[11px] font-mono text-slate-500">
                                                            {row.training_code} ·{' '}
                                                            {row.category_label ?? row.category}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <span
                                                            className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${tierBadgeClass(row.training_tier)}`}
                                                        >
                                                            {row.training_tier_label ??
                                                                row.training_tier}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-2.5 font-mono text-slate-600">
                                                        {row.scheduled_date}
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <span
                                                            className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusBadgeClass(row.completion_status)}`}
                                                        >
                                                            {row.completion_status_label ??
                                                                row.completion_status}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums font-semibold">
                                                        {row.score ?? '—'}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                                                        {canManage && (
                                                            <>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        openEditTrainingModal(row)
                                                                    }
                                                                    className="rounded border border-slate-300 bg-white px-2.5 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                                                >
                                                                    Edit
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setDeleteTarget({
                                                                            url: `/hrd/trainings/${row.id}/delete`,
                                                                            title: 'Hapus Pelatihan / Sertifikasi',
                                                                            description: `Hapus data pelatihan "${row.training_name}" (${row.training_code}) milik ${row.full_name}?`,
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
                                                            </>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                                </div>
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

            {/* 7-Indicator Breakdown + Personal Logs Modal */}
            <Modal
                open={detail !== null}
                onClose={() => visitHrd({ page: filters.page, detail: null })}
                size="2xl"
                title={detail ? `Profil & Rincian HRD — ${detail.employee.full_name}` : ''}
                subtitle={
                    detail ? (
                        <span className="font-mono">
                            {detail.employee.employee_code} · {detail.employee.department_name}
                            {detail.employee.position_name
                                ? ` · ${detail.employee.position_name}`
                                : ''}
                            {detail.evaluation.profile_code
                                ? ` · Profil ${detail.evaluation.profile_code}`
                                : ''}
                        </span>
                    ) : undefined
                }
                footer={
                    <button
                        type="button"
                        onClick={() => visitHrd({ page: filters.page, detail: null })}
                        className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                    >
                        Tutup
                    </button>
                }
            >
                {detail && (
                    <div className="space-y-4">
                        {/* Header Score Banner */}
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
                                <p className="text-3xl font-bold font-mono tabular-nums text-[#1E4D8C]">
                                    {detail.evaluation.total_score ?? 'PENDING'}
                                </p>
                            </div>
                        </div>

                        {/* Sub-Tabs inside Detail Modal */}
                        <div className="flex flex-wrap items-center gap-1.5 border-b border-slate-200 pb-2.5">
                            {(
                                [
                                    { id: 'indicators', label: 'Skor Indikator HRD', count: null },
                                    {
                                        id: 'attendance',
                                        label: 'Log Absensi',
                                        count: detailLogs?.attendance.length ?? 0,
                                    },
                                    {
                                        id: 'leaves',
                                        label: 'Cuti & Sakit Resmi',
                                        count: detailLogs?.leaves.length ?? 0,
                                    },
                                    {
                                        id: 'disciplinary',
                                        label: 'Disiplin (SP)',
                                        count: detailLogs?.disciplinary.length ?? 0,
                                    },
                                    {
                                        id: 'training',
                                        label: 'Pelatihan',
                                        count: detailLogs?.training.length ?? 0,
                                    },
                                ] as const
                            ).map((t) => {
                                const active = detailTab === t.id;
                                return (
                                    <button
                                        key={t.id}
                                        type="button"
                                        onClick={() => setDetailTab(t.id)}
                                        className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold transition-colors cursor-pointer ${
                                            active
                                                ? 'bg-[#1E4D8C] text-white shadow-xs'
                                                : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                                        }`}
                                    >
                                        <span>{t.label}</span>
                                        {t.count !== null && (
                                            <span
                                                className={`rounded-full px-1.5 py-0.2 font-mono text-[10px] ${
                                                    active
                                                        ? 'bg-white/20 text-white'
                                                        : 'bg-white text-slate-600'
                                                }`}
                                            >
                                                {t.count}
                                            </span>
                                        )}
                                    </button>
                                );
                            })}
                        </div>

                        {/* Modal Tab 1: Indikator HRD */}
                        {detailTab === 'indicators' && (
                            <div className="space-y-4">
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
                                                    <td className="px-3 py-2.5 text-right font-mono tabular-nums text-[#1E4D8C]">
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

                                <div className="rounded-lg border border-slate-200 bg-slate-50/80 px-3.5 py-2.5 text-[11px] text-slate-600 space-y-1">
                                    <p className="font-semibold text-slate-800">
                                        Transparansi Formula &amp; Aturan Penalti HRD
                                    </p>
                                    <p>
                                        • <strong>ATT (40%) / PNC (20%) / WHC (10%):</strong> Cuti &amp; sakit sah
                                        tidak memotong skor; jadwal sebelum tanggal bergabung karyawan dikecualikan.
                                        Toleransi keterlambatan masuk 5 menit; pulang cepat tidak dikenakan penalti
                                        (hanya keterlambatan masuk yang mengurangi jam kerja efektif). Alpha
                                        memengaruhi kehadiran progresif, rasio tepat waktu, jam kerja efektif,
                                        serta batas atas skor (Alpha Cap &ge;3x Alpha).
                                    </p>
                                    <p>
                                        • <strong>DSP (20%):</strong> Menghitung akumulasi surat disiplin
                                        terverifikasi (<code>active</code>/<code>expired</code>) s.d. akhir periode;
                                        surat dicabut/draf dikecualikan. Coaching, SP1, SP2, SP3, dan Skorsing
                                        mengurangi nilai disiplin sesuai tingkat sanksinya.
                                    </p>
                                    <p>
                                        • <strong>TRN (10% · Tambahan):</strong> Pelatihan berlaku selamanya dalam
                                        3 tingkat (Sertifikasi &gt; Wajib/Drill &gt; Rutin). Karyawan yang belum
                                        pernah mengikuti pelatihan bernilai 0 hingga tercatat lulus pelatihan.
                                    </p>
                                    <p className="text-slate-500">
                                        Catatan pembulatan: Skor Total HRD menjumlahkan kontribusi presisi 4 desimal
                                        sebelum dibulatkan ke 2 desimal (half-up), sehingga jumlah kolom kontribusi
                                        tampilan dapat berselisih ±0,01.
                                    </p>
                                </div>
                            </div>
                        )}

                        {/* Modal Tab 2: Personal Log Absensi */}
                        {detailTab === 'attendance' && (
                            <div className="space-y-2">
                                <p className="text-[11px] text-slate-500">
                                    Menampilkan catatan absensi <strong>{detail.employee.full_name}</strong>{' '}
                                    pada periode <strong>{filters.periodLabel}</strong>.
                                </p>
                                <div className="overflow-x-auto max-h-96 overflow-y-auto border border-slate-200 rounded-lg">
                                    <table className="w-full text-left text-xs">
                                        <thead className="sticky top-0 bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-3 py-2">Tanggal</th>
                                                <th className="px-3 py-2 text-center">Masuk / Pulang</th>
                                                <th className="px-3 py-2 text-center">Telat / Efektif</th>
                                                <th className="px-3 py-2">Status</th>
                                                <th className="px-3 py-2">Sumber</th>
                                                <th className="px-3 py-2">Catatan</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {!detailLogs || detailLogs.attendance.length === 0 ? (
                                                <tr>
                                                    <td
                                                        colSpan={6}
                                                        className="px-3 py-8 text-center text-slate-500"
                                                    >
                                                        Belum ada log absensi pada periode {filters.periodLabel}.
                                                    </td>
                                                </tr>
                                            ) : (
                                                detailLogs.attendance.map((row) => (
                                                    <tr key={row.id} className="hover:bg-slate-50/80">
                                                        <td className="px-3 py-2 font-mono text-slate-800 whitespace-nowrap">
                                                            {formatDateId(row.attendance_date)}
                                                        </td>
                                                        <td className="px-3 py-2 text-center font-mono tabular-nums text-slate-700 whitespace-nowrap">
                                                            {row.clock_in ?? '--:--'} /{' '}
                                                            {row.clock_out ?? '--:--'}
                                                        </td>
                                                        <td className="px-3 py-2 text-center font-mono tabular-nums text-slate-600 whitespace-nowrap">
                                                            {row.late_minutes}m /{' '}
                                                            {row.actual_work_minutes}m
                                                        </td>
                                                        <td className="px-3 py-2 whitespace-nowrap">
                                                            <span
                                                                className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusBadgeClass(row.status)}`}
                                                            >
                                                                {row.status_label}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2 text-[11px] font-mono text-slate-500 whitespace-nowrap">
                                                            {row.source}
                                                            {row.is_locked ? ' [LOCK]' : ''}
                                                        </td>
                                                        <td className="px-3 py-2 text-slate-600 max-w-xs truncate">
                                                            {row.notes || '—'}
                                                        </td>
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}

                        {/* Modal Tab 3: Personal Cuti & Sakit Resmi */}
                        {detailTab === 'leaves' && (
                            <div className="space-y-2">
                                <p className="text-[11px] text-slate-500">
                                    Riwayat pengajuan cuti &amp; sakit resmi milik{' '}
                                    <strong>{detail.employee.full_name}</strong>.
                                </p>
                                <div className="overflow-x-auto max-h-96 overflow-y-auto border border-slate-200 rounded-lg">
                                    <table className="w-full text-left text-xs">
                                        <thead className="sticky top-0 bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-3 py-2">Jenis</th>
                                                <th className="px-3 py-2">Periode</th>
                                                <th className="px-3 py-2 text-center">Hari</th>
                                                <th className="px-3 py-2">Status</th>
                                                <th className="px-3 py-2">Keterangan</th>
                                                <th className="px-3 py-2 text-right">Lampiran</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {!detailLogs || detailLogs.leaves.length === 0 ? (
                                                <tr>
                                                    <td
                                                        colSpan={6}
                                                        className="px-3 py-8 text-center text-slate-500"
                                                    >
                                                        Tidak ada catatan cuti atau sakit resmi.
                                                    </td>
                                                </tr>
                                            ) : (
                                                detailLogs.leaves.map((row) => (
                                                    <tr key={row.id} className="hover:bg-slate-50/80">
                                                        <td className="px-3 py-2 font-medium text-slate-800 whitespace-nowrap">
                                                            {row.leave_type_label}
                                                        </td>
                                                        <td className="px-3 py-2 font-mono text-slate-600 whitespace-nowrap">
                                                            {formatDateId(row.start_date)} s/d{' '}
                                                            {formatDateId(row.end_date)}
                                                        </td>
                                                        <td className="px-3 py-2 text-center font-mono font-semibold tabular-nums">
                                                            {row.total_days}h
                                                        </td>
                                                        <td className="px-3 py-2 whitespace-nowrap">
                                                            <span
                                                                className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusBadgeClass(row.approval_status)}`}
                                                            >
                                                                {row.approval_status}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2 text-slate-600 max-w-xs">
                                                            {row.reason || '—'}
                                                        </td>
                                                        <td className="px-3 py-2 text-right whitespace-nowrap">
                                                            {row.has_document ? (
                                                                <a
                                                                    href={`/hrd/leaves/${row.id}/document`}
                                                                    className="text-[#1E4D8C] hover:underline font-medium"
                                                                >
                                                                    Lihat
                                                                </a>
                                                            ) : (
                                                                <span className="text-slate-400">—</span>
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}

                        {/* Modal Tab 4: Personal Disiplin (SP) */}
                        {detailTab === 'disciplinary' && (
                            <div className="space-y-2">
                                <p className="text-[11px] text-slate-500">
                                    Riwayat surat peringatan (SP) &amp; tindakan disiplin sepanjang masa
                                    kerja milik <strong>{detail.employee.full_name}</strong>.
                                </p>
                                <div className="overflow-x-auto max-h-96 overflow-y-auto border border-slate-200 rounded-lg">
                                    <table className="w-full text-left text-xs">
                                        <thead className="sticky top-0 bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-3 py-2">Jenis &amp; No. Surat</th>
                                                <th className="px-3 py-2">Masa Berlaku</th>
                                                <th className="px-3 py-2">Kategori &amp; Uraian</th>
                                                <th className="px-3 py-2">Status</th>
                                                <th className="px-3 py-2 text-right">Scan</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {!detailLogs || detailLogs.disciplinary.length === 0 ? (
                                                <tr>
                                                    <td
                                                        colSpan={5}
                                                        className="px-3 py-8 text-center text-slate-500"
                                                    >
                                                        Tidak ada catatan surat peringatan (SP). Rekam jejak disiplin bersih.
                                                    </td>
                                                </tr>
                                            ) : (
                                                detailLogs.disciplinary.map((row) => (
                                                    <tr key={row.id} className="hover:bg-slate-50/80">
                                                        <td className="px-3 py-2 whitespace-nowrap">
                                                            <p className="font-semibold text-slate-900">
                                                                {row.letter_type_label}
                                                            </p>
                                                            <p className="text-[11px] font-mono text-slate-500">
                                                                {row.letter_number}
                                                            </p>
                                                        </td>
                                                        <td className="px-3 py-2 font-mono text-slate-600 whitespace-nowrap">
                                                            {formatDateId(row.issued_date)} s/d{' '}
                                                            {row.valid_until
                                                                ? formatDateId(row.valid_until)
                                                                : '—'}
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <p className="font-medium text-slate-800">
                                                                {row.violation_category}
                                                            </p>
                                                            {row.description && (
                                                                <p className="text-[11px] text-slate-500 mt-0.5">
                                                                    {row.description}
                                                                </p>
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2 whitespace-nowrap">
                                                            <span
                                                                className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusBadgeClass(row.status)}`}
                                                            >
                                                                {row.status}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2 text-right whitespace-nowrap">
                                                            {row.has_document ? (
                                                                <a
                                                                    href={`/hrd/disciplinary/${row.id}/document`}
                                                                    className="text-[#1E4D8C] hover:underline font-medium"
                                                                >
                                                                    Scan SP
                                                                </a>
                                                            ) : (
                                                                <span className="text-slate-400">—</span>
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}

                        {/* Modal Tab 5: Personal Pelatihan */}
                        {detailTab === 'training' && (
                            <div className="space-y-2">
                                <p className="text-[11px] text-slate-500">
                                    Riwayat pelatihan &amp; sertifikasi (berlaku selamanya) milik{' '}
                                    <strong>{detail.employee.full_name}</strong>.
                                </p>
                                <div className="overflow-x-auto max-h-96 overflow-y-auto border border-slate-200 rounded-lg">
                                    <table className="w-full text-left text-xs">
                                        <thead className="sticky top-0 bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-3 py-2">Pelatihan</th>
                                                <th className="px-3 py-2">Tingkat</th>
                                                <th className="px-3 py-2">Jadwal / Selesai</th>
                                                <th className="px-3 py-2">Status</th>
                                                <th className="px-3 py-2 text-right">Post-Test</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {!detailLogs || detailLogs.training.length === 0 ? (
                                                <tr>
                                                    <td
                                                        colSpan={5}
                                                        className="px-3 py-8 text-center text-slate-500"
                                                    >
                                                        Belum ada catatan pelatihan atau sertifikasi.
                                                    </td>
                                                </tr>
                                            ) : (
                                                detailLogs.training.map((row) => (
                                                    <tr key={row.id} className="hover:bg-slate-50/80">
                                                        <td className="px-3 py-2">
                                                            <p className="font-semibold text-slate-900">
                                                                {row.training_name}
                                                            </p>
                                                            <p className="text-[11px] font-mono text-slate-500">
                                                                {row.training_code} ·{' '}
                                                                {row.category_label ?? row.category}
                                                            </p>
                                                        </td>
                                                        <td className="px-3 py-2 whitespace-nowrap">
                                                            <span
                                                                className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${tierBadgeClass(row.training_tier)}`}
                                                            >
                                                                {row.training_tier_label ??
                                                                    row.training_tier}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2 font-mono text-slate-600 whitespace-nowrap">
                                                            {formatDateId(row.scheduled_date)}
                                                            {row.completed_date
                                                                ? ` → ${formatDateId(row.completed_date)}`
                                                                : ''}
                                                        </td>
                                                        <td className="px-3 py-2 whitespace-nowrap">
                                                            <span
                                                                className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusBadgeClass(row.completion_status)}`}
                                                            >
                                                                {row.completion_status_label ??
                                                                    row.completion_status}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2 text-right font-mono tabular-nums font-semibold">
                                                            {row.score ?? '—'}
                                                        </td>
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}
                    </div>
                )}
            </Modal>

            {/* Fingerprint CSV Import Modal */}
            <Modal
                open={showFpModal}
                onClose={closeFpModal}
                preventClose={fpBusy}
                size="md"
                title="Impor Log Mesin Fingerprint (.csv)"
                subtitle="Mendukung export mentah 3 kolom tanpa header (YYYY-MM-DD HH:MM:SS,MASUK|PULANG,PIN)."
            >
                <form onSubmit={submitFingerprint} className="space-y-4">
                    <div className="space-y-1.5 text-xs text-slate-600">
                        <p>
                            Otomatis menjalankan dedup 10 menit, shift Jumat 90m, lembur pagi/libur,
                            dan 3 shift Security.
                        </p>
                        <a
                            href="/hrd/fingerprint-template"
                            className="inline-block font-semibold text-[#1E4D8C] hover:underline"
                        >
                            Unduh Template CSV Terstruktur
                        </a>
                    </div>

                    <div>
                        <input
                            key={fpFileKey}
                            type="file"
                            accept=".csv,.txt"
                            onChange={(e) => setFpFile(e.target.files?.[0] ?? null)}
                            className="block w-full text-xs text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-[#EEF4FC] file:px-3 file:py-2 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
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

                    <div>
                        <label className="flex items-start gap-2 text-xs text-amber-800 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={fpConfirmOverwrite}
                                onChange={(e) => setFpConfirmOverwrite(e.target.checked)}
                                className="mt-0.5 rounded border-slate-300"
                            />
                            <span>Konfirmasi timpa absensi/jadwal yang sudah ada pada rentang impor</span>
                        </label>
                        {errors.confirm_overwrite && (
                            <p className="mt-1 text-xs text-red-600">{errors.confirm_overwrite}</p>
                        )}
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={closeFpModal}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={!fpFile || fpBusy}
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                        >
                            {fpBusy ? 'Memproses...' : 'Jalankan Impor CSV'}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* Daily Absence Excel (.xlsx) Dry-Run Reconciliation Modal */}
            <Modal
                open={showExcelModal}
                onClose={closeExcelModal}
                preventClose={excelBusy}
                size="xl"
                title="Impor & Rekonsiliasi Rekap Absen Harian (.xlsx)"
                subtitle="Dry-Run terlebih dahulu untuk meninjau reklasifikasi SAKIT Nx & konflik fingerprint (Rule A1)."
            >
                <div className="space-y-4">
                            <form onSubmit={submitAbsencePreview} className="space-y-3">
                                <input
                                    key={excelFileKey}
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

                                <div>
                                    <label className="flex items-start gap-2 text-xs text-amber-800 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={excelConfirmOverwrite}
                                            onChange={(e) => setExcelConfirmOverwrite(e.target.checked)}
                                            className="mt-0.5 rounded border-slate-300"
                                        />
                                        <span>Konfirmasi timpa data absensi yang sudah ada saat impor</span>
                                    </label>
                                    {errors.confirm_overwrite && (
                                        <p className="mt-1 text-xs text-red-600">
                                            {errors.confirm_overwrite}
                                        </p>
                                    )}
                                </div>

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
            </Modal>

            {/* MODAL 1: Generate Monthly Schedules */}
            <Modal
                open={showScheduleModal}
                onClose={closeScheduleModal}
                size="sm"
                title={`Generate Jadwal Kerja (${filters.month})`}
                subtitle="Otomatis membuat jadwal hari kerja (termasuk istirahat Jumat 90 menit = 480 mnt efektif)."
            >
                <form onSubmit={submitGenerateSchedules} className="space-y-3.5">
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Kode Shift *</label>
                            <input
                                type="text"
                                required
                                value={schedForm.shift_code}
                                onChange={(e) =>
                                    setSchedForm({ ...schedForm, shift_code: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono uppercase"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Istirahat (Menit) *</label>
                            <input
                                type="number"
                                required
                                min={0}
                                max={180}
                                value={schedForm.break_minutes}
                                onChange={(e) =>
                                    setSchedForm({ ...schedForm, break_minutes: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Jam Masuk *</label>
                            <input
                                type="time"
                                required
                                value={schedForm.scheduled_start}
                                onChange={(e) =>
                                    setSchedForm({ ...schedForm, scheduled_start: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Jam Pulang *</label>
                            <input
                                type="time"
                                required
                                value={schedForm.scheduled_end}
                                onChange={(e) =>
                                    setSchedForm({ ...schedForm, scheduled_end: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>
                    <label className="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={schedForm.include_saturday}
                            onChange={(e) =>
                                setSchedForm({ ...schedForm, include_saturday: e.target.checked })
                            }
                            className="rounded border-slate-300"
                        />
                        <span>Sertakan hari Sabtu sebagai hari kerja (6 hari/minggu)</span>
                    </label>
                    <div>
                        <label className="flex items-start gap-2 text-xs text-amber-800 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={scheduleConfirmOverwrite}
                                onChange={(e) => setScheduleConfirmOverwrite(e.target.checked)}
                                className="mt-0.5 rounded border-slate-300"
                            />
                            <span>Konfirmasi timpa jadwal yang sudah ada pada bulan terpilih</span>
                        </label>
                        {(errors.confirm_overwrite || errors.month || errors.scheduled_end) && (
                            <p className="mt-1 text-xs text-red-600">
                                {errors.confirm_overwrite ?? errors.month ?? errors.scheduled_end}
                            </p>
                        )}
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={closeScheduleModal}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Generate Jadwal
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 2: Record Single Attendance */}
            <Modal
                open={showAttendanceModal}
                onClose={closeAttendanceModal}
                size="md"
                title="Catat / Verifikasi Absensi Harian"
                subtitle="Rekonsiliasi otomatis jam masuk/pulang terhadap jadwal shift karyawan."
            >
                <form onSubmit={submitAttendance} className="space-y-3.5">
                    <div>
                        <label className="block font-medium mb-1">Karyawan *</label>
                        <EmployeePicker
                            value={attEmpId}
                            selectedLabel={attEmpLabel}
                            onChange={(id, lbl) => {
                                setAttEmpId(id);
                                setAttEmpLabel(lbl);
                            }}
                        />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Tanggal *</label>
                            <input
                                type="date"
                                required
                                value={attForm.attendance_date}
                                onChange={(e) =>
                                    setAttForm({ ...attForm, attendance_date: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Status (Kosong = Auto dari Jam)
                            </label>
                            <select
                                value={attForm.status}
                                onChange={(e) => setAttForm({ ...attForm, status: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="">Otomatis (Rekonsiliasi Jam)</option>
                                {ATTENDANCE_STATUS_OPTIONS.filter((o) => o.value !== '').map(
                                    (opt) => (
                                        <option key={opt.value} value={opt.value}>
                                            {opt.label}
                                        </option>
                                    ),
                                )}
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Jam Masuk (Clock-In)</label>
                            <input
                                type="time"
                                value={attForm.clock_in}
                                onChange={(e) =>
                                    setAttForm({ ...attForm, clock_in: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Jam Pulang (Clock-Out)</label>
                            <input
                                type="time"
                                value={attForm.clock_out}
                                onChange={(e) =>
                                    setAttForm({ ...attForm, clock_out: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>
                    <div>
                        <label className="flex items-start gap-2 text-xs text-amber-800 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={attendanceConfirmOverwrite}
                                onChange={(e) => setAttendanceConfirmOverwrite(e.target.checked)}
                                className="mt-0.5 rounded border-slate-300"
                            />
                            <span>Konfirmasi timpa absensi karyawan pada tanggal ini bila sudah ada</span>
                        </label>
                        {(errors.confirm_overwrite ||
                            errors.attendance_date ||
                            errors.employee_id ||
                            errors.clock_out) && (
                            <p className="mt-1 text-xs text-red-600">
                                {errors.confirm_overwrite ??
                                    errors.attendance_date ??
                                    errors.employee_id ??
                                    errors.clock_out}
                            </p>
                        )}
                    </div>
                    <div>
                        <label className="block font-medium mb-1">Catatan Verifikasi</label>
                        <input
                            type="text"
                            value={attForm.notes}
                            onChange={(e) => setAttForm({ ...attForm, notes: e.target.value })}
                            placeholder="Opsional..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={closeAttendanceModal}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Simpan Absensi
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 3: Leave Record */}
            <Modal
                open={showLeaveModal}
                onClose={() => setShowLeaveModal(false)}
                size="md"
                title="Catat Cuti / Sakit Resmi"
                subtitle="Cuti dan sakit dengan keterangan sah tidak mengurangi skor kehadiran karyawan."
            >
                <form onSubmit={submitLeave} className="space-y-3.5">
                    <div>
                        <label className="block font-medium mb-1">Karyawan *</label>
                        <EmployeePicker
                            value={leaveEmpId}
                            selectedLabel={leaveEmpLabel}
                            onChange={(id, lbl) => {
                                setLeaveEmpId(id);
                                setLeaveEmpLabel(lbl);
                            }}
                        />
                    </div>
                    <div>
                        <label className="block font-medium mb-1">Jenis Cuti / Izin *</label>
                        <select
                            value={leaveForm.leave_type}
                            onChange={(e) =>
                                setLeaveForm({ ...leaveForm, leave_type: e.target.value })
                            }
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                        >
                            {LEAVE_TYPE_OPTIONS.map((lt) => (
                                <option key={lt.value} value={lt.value}>
                                    {lt.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Mulai *</label>
                            <input
                                type="date"
                                required
                                value={leaveForm.start_date}
                                onChange={(e) =>
                                    setLeaveForm({ ...leaveForm, start_date: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Selesai *</label>
                            <input
                                type="date"
                                required
                                value={leaveForm.end_date}
                                onChange={(e) =>
                                    setLeaveForm({ ...leaveForm, end_date: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>
                    <div>
                        <label className="block font-medium mb-1">
                            Keterangan / Alasan (min 5 karakter) *
                        </label>
                        <textarea
                            rows={2}
                            required
                            minLength={5}
                            value={leaveForm.reason}
                            onChange={(e) => setLeaveForm({ ...leaveForm, reason: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium mb-1">
                            Lampiran Surat Dokter / Izin (PDF/JPG/PNG)
                        </label>
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            onChange={(e) => setLeaveDoc(e.target.files?.[0] ?? null)}
                            className="w-full text-xs text-slate-600 file:mr-2.5 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-2.5 file:py-1.5 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                        />
                    </div>
                    <label className="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={leaveForm.auto_approve}
                            onChange={(e) =>
                                setLeaveForm({ ...leaveForm, auto_approve: e.target.checked })
                            }
                            className="rounded border-slate-300"
                        />
                        <span>Setujui langsung &amp; sinkronkan ke absensi (tanpa penalti)</span>
                    </label>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setShowLeaveModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Simpan Cuti
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 4: Issue Official Disciplinary Letter (SP) */}
            <Modal
                open={showDiscModal}
                onClose={() => setShowDiscModal(false)}
                size="md"
                tone="danger"
                title="Terbitkan Catatan Disiplin / SP Resmi"
                subtitle="Hanya surat dengan nomor resmi terverifikasi yang memotong indikator Disiplin & Peraturan."
            >
                <form onSubmit={submitDisciplinary} className="space-y-3.5">
                    <div>
                        <label className="block font-medium mb-1">Karyawan *</label>
                        <EmployeePicker
                            value={discEmpId}
                            selectedLabel={discEmpLabel}
                            onChange={(id, lbl) => {
                                setDiscEmpId(id);
                                setDiscEmpLabel(lbl);
                            }}
                        />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Jenis Surat *</label>
                            <select
                                value={discForm.letter_type}
                                onChange={(e) =>
                                    setDiscForm({ ...discForm, letter_type: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                {LETTER_TYPE_OPTIONS.map((lt) => (
                                    <option key={lt.value} value={lt.value}>
                                        {lt.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Nomor Surat Resmi *</label>
                            <input
                                type="text"
                                required
                                placeholder="SP1/HRD/2026/12/001"
                                value={discForm.letter_number}
                                onChange={(e) =>
                                    setDiscForm({ ...discForm, letter_number: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono uppercase"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Tanggal Terbit *</label>
                            <input
                                type="date"
                                required
                                value={discForm.issued_date}
                                onChange={(e) =>
                                    setDiscForm({ ...discForm, issued_date: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Berlaku Sampai</label>
                            <input
                                type="date"
                                value={discForm.valid_until}
                                onChange={(e) =>
                                    setDiscForm({ ...discForm, valid_until: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>
                    <div>
                        <label className="block font-medium mb-1">Kategori Pelanggaran *</label>
                        <input
                            type="text"
                            required
                            placeholder="Contoh: Ketidakhadiran Tanpa Keterangan"
                            value={discForm.violation_category}
                            onChange={(e) =>
                                setDiscForm({ ...discForm, violation_category: e.target.value })
                            }
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium mb-1">
                            Uraian Pelanggaran (min 5 karakter) *
                        </label>
                        <textarea
                            rows={2}
                            required
                            minLength={5}
                            value={discForm.description}
                            onChange={(e) =>
                                setDiscForm({ ...discForm, description: e.target.value })
                            }
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium mb-1">
                            Scan Dokumen Resmi SP (PDF/JPG/PNG)
                        </label>
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            onChange={(e) => setDiscDoc(e.target.files?.[0] ?? null)}
                            className="w-full text-xs text-slate-600 file:mr-2.5 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-2.5 file:py-1.5 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                        />
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setShowDiscModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-red-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-red-700 cursor-pointer"
                        >
                            Terbitkan SP
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 5: Revoke SP */}
            <Modal
                open={revokeTarget !== null}
                onClose={() => setRevokeTarget(null)}
                size="sm"
                tone="warning"
                title="Cabut Surat Peringatan (Revoke)"
                subtitle={
                    revokeTarget
                        ? `${revokeTarget.letter_number} — ${revokeTarget.full_name}. Surat diubah menjadi Dicabut dengan jejak audit.`
                        : undefined
                }
            >
                {revokeTarget && (
                    <form onSubmit={submitRevoke} className="space-y-3.5">
                        <div>
                            <label className="block font-medium mb-1">
                                Alasan Resmi Pencabutan (min 5 karakter) *
                            </label>
                            <textarea
                                rows={3}
                                required
                                minLength={5}
                                value={revokeReason}
                                onChange={(e) => setRevokeReason(e.target.value)}
                                placeholder="Alasan pencabutan SP untuk jejak audit..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setRevokeTarget(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                Konfirmasi Pencabutan
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* MODAL 6: 3-Tier Training Record (Create / Edit) */}
            <Modal
                open={showTrainingModal}
                onClose={() => setShowTrainingModal(false)}
                size="lg"
                title={
                    editingTrainingId
                        ? 'Perbarui Catatan Pelatihan Karyawan'
                        : 'Catat Pelatihan Karyawan (3 Tingkat Nilai)'
                }
                subtitle="Sertifikasi / Post-Test (Nilai Tinggi) · Training / Drill Wajib (Nilai Sedang) · Training Rutin (Nilai Kecil)."
            >
                <form onSubmit={submitTraining} className="space-y-4">
                    <div>
                        <label className="block font-medium mb-1">Karyawan *</label>
                        {editingTrainingId ? (
                            <input
                                type="text"
                                readOnly
                                value={trnEmpLabel ?? ''}
                                className="w-full rounded-lg border border-slate-200 bg-slate-100 px-3 py-1.5 text-slate-700"
                            />
                        ) : (
                            <EmployeePicker
                                value={trnEmpId}
                                selectedLabel={trnEmpLabel}
                                onChange={(id, lbl) => {
                                    setTrnEmpId(id);
                                    setTrnEmpLabel(lbl);
                                }}
                            />
                        )}
                    </div>

                    {/* 3-Tier Visual Selector */}
                    <div className="space-y-1.5">
                        <label className="block font-medium">
                            Tingkat / Bobot Penilaian Pelatihan *
                        </label>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                            {TRAINING_TIER_OPTIONS.map((opt) => {
                                const selected = trnForm.training_tier === opt.value;
                                return (
                                    <button
                                        key={opt.value}
                                        type="button"
                                        onClick={() =>
                                            setTrnForm({ ...trnForm, training_tier: opt.value })
                                        }
                                        className={`text-left rounded-lg border p-2.5 transition-colors cursor-pointer ${
                                            selected
                                                ? 'border-[#1E4D8C] bg-[#EEF4FC]/80 ring-1 ring-[#1E4D8C]'
                                                : 'border-slate-200 bg-white hover:bg-slate-50'
                                        }`}
                                    >
                                        <p className="text-xs font-semibold text-slate-900">
                                            {opt.short}
                                        </p>
                                        <p className="mt-1 text-[11px] leading-snug text-slate-600">
                                            {opt.desc}
                                        </p>
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Kode *</label>
                            <input
                                type="text"
                                required
                                placeholder="CERT-QC-01"
                                value={trnForm.training_code}
                                onChange={(e) =>
                                    setTrnForm({ ...trnForm, training_code: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono uppercase"
                            />
                        </div>
                        <div className="sm:col-span-2">
                            <label className="block font-medium mb-1">Nama Pelatihan *</label>
                            <input
                                type="text"
                                required
                                placeholder="Contoh: Sertifikasi QC Endline / Drill Wajib APAR"
                                value={trnForm.training_name}
                                onChange={(e) =>
                                    setTrnForm({ ...trnForm, training_name: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <div className="flex items-center justify-between mb-1">
                                <label className="block font-medium">Kategori *</label>
                                <button
                                    type="button"
                                    onClick={() =>
                                        setTrnForm({
                                            ...trnForm,
                                            category:
                                                trnForm.category === '__custom__'
                                                    ? categoryOptions[0]?.value ?? 'sop'
                                                    : '__custom__',
                                        })
                                    }
                                    className="text-[11px] font-semibold text-[#1E4D8C] hover:underline cursor-pointer"
                                >
                                    {trnForm.category === '__custom__'
                                        ? '← Pilih dari Daftar'
                                        : '+ Ketik Kategori Baru'}
                                </button>
                            </div>
                            {trnForm.category === '__custom__' ? (
                                <input
                                    type="text"
                                    required
                                    maxLength={100}
                                    placeholder="Ketik kategori baru (mis. Sertifikasi QC Endline)"
                                    value={trnForm.custom_category}
                                    onChange={(e) =>
                                        setTrnForm({
                                            ...trnForm,
                                            custom_category: e.target.value,
                                        })
                                    }
                                    className="w-full rounded-lg border border-[#1E4D8C] bg-[#EEF4FC]/40 px-3 py-1.5"
                                />
                            ) : (
                                <select
                                    value={trnForm.category}
                                    onChange={(e) =>
                                        setTrnForm({ ...trnForm, category: e.target.value })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    {categoryOptions.map((c) => (
                                        <option key={c.value} value={c.value}>
                                            {c.label}
                                        </option>
                                    ))}
                                    <option value="__custom__">+ Ketik Kategori Baru...</option>
                                </select>
                            )}
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Status Penyelesaian *</label>
                            <select
                                value={trnForm.completion_status}
                                onChange={(e) =>
                                    setTrnForm({ ...trnForm, completion_status: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                {TRAINING_STATUS_OPTIONS.map((st) => (
                                    <option key={st.value} value={st.value}>
                                        {st.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Tanggal Jadwal *</label>
                            <input
                                type="date"
                                required
                                value={trnForm.scheduled_date}
                                onChange={(e) =>
                                    setTrnForm({ ...trnForm, scheduled_date: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Tanggal Selesai (Opsional)
                            </label>
                            <input
                                type="date"
                                value={trnForm.completed_date}
                                onChange={(e) =>
                                    setTrnForm({ ...trnForm, completed_date: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">
                                Nilai Post-Test / Ujian (0–100)
                                {trnForm.training_tier === 'certification' && (
                                    <span className="ml-1 text-[11px] font-normal text-[#1E4D8C]">
                                        (Memengaruhi skor Sertifikasi)
                                    </span>
                                )}
                            </label>
                            <input
                                type="number"
                                step="0.01"
                                min={0}
                                max={100}
                                placeholder={
                                    trnForm.training_tier === 'certification'
                                        ? 'Contoh: 92.50 (kosong = 100)'
                                        : 'Opsional'
                                }
                                value={trnForm.score}
                                onChange={(e) => setTrnForm({ ...trnForm, score: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Catatan (Opsional)</label>
                            <input
                                type="text"
                                value={trnForm.notes}
                                onChange={(e) => setTrnForm({ ...trnForm, notes: e.target.value })}
                                placeholder="Penyelenggara, nomor sertifikat, hasil evaluasi..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setShowTrainingModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Simpan Pelatihan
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
        </>
    );
}
