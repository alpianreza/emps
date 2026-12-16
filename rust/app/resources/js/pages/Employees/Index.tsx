import { Head, Link, router, usePage } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { useState } from 'react';
import AppHeader from '../../components/AppHeader';
import InfoTooltip from '../../components/InfoTooltip';
import CircularProgressOverlay from '../../components/CircularProgressOverlay';
import EmployeePicker from '../../components/EmployeePicker';
import Modal from '../../components/Modal';
import { useImportProgress } from '../../lib/useImportProgress';
import { useLiveSearch } from '../../lib/useLiveSearch';

interface SimpleOption {
    id: number;
    code: string;
    name: string;
    department_id: number | null;
}

interface EmployeeRow {
    id: number;
    employee_code: string;
    nik: string | null;
    kk_number: string | null;
    education_level: string | null;
    full_name: string;
    gender: string;
    join_date: string;
    department_id: number;
    department_name: string;
    section_id: number | null;
    section_name: string | null;
    position_id: number;
    position_name: string;
    work_location_id: number;
    work_location_name: string;
    supervisor_id: number | null;
    supervisor_label: string | null;
    employment_type: string;
    employment_type_label: string;
    duty_kind: string;
    duty_kind_label: string;
    employment_status: string;
    employment_status_label: string;
    contract_start: string | null;
    contract_end: string | null;
    email: string | null;
    phone: string | null;
    notes: string | null;
}

interface BulkProvisionReport {
    token: string | null;
    dept_label: string;
    total_candidates: number;
    created_count: number;
    reset_count: number;
    skipped_existing: number;
    skipped_privileged: number;
    skipped_conflicts: number;
    total_generated: number;
}

interface MasterlistReport {
    total_read: number;
    created: number;
    updated: number;
    skipped: number;
    active_imported: number;
    exited_imported: number;
    sections_created: number;
    positions_created: number;
    errors: string[];
}

interface PageProps {
    canCreate: boolean;
    canUpdate: boolean;
    canRecordMovement: boolean;
    filters: {
        search: string;
        departmentId: number | null;
        status: string | null;
        employmentType: string | null;
        dutyKind: string | null;
        page: number;
    };
    stats: {
        total: number;
        active: number;
        pkwt: number;
        pkwtt: number;
        duty_contract: number;
        duty_all_in: number;
        exited: number;
    };
    employees: {
        rows: EmployeeRow[];
        page: number;
        last_page: number;
        total: number;
    };
    departments: SimpleOption[];
    allDepartments?: SimpleOption[];
    sections: SimpleOption[];
    positions: SimpleOption[];
    locations: SimpleOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const EMP_TYPES = [
    { value: 'pkwt', label: 'Kontrak (PKWT)' },
    { value: 'pkwtt', label: 'Karyawan Tetap (PKWTT)' },
    { value: 'probation', label: 'Masa Percobaan' },
    { value: 'daily', label: 'Harian Lepas' },
];

const DUTY_KINDS = [
    { value: 'contract', label: 'Kontrak (Lembur Dibayar)' },
    { value: 'all_in', label: 'All-In (Tanpa Lembur)' },
];

const EMP_STATUSES = [
    { value: 'active', label: 'Aktif' },
    { value: 'probation', label: 'Percobaan' },
    { value: 'suspended', label: 'Skorsing' },
    { value: 'resigned', label: 'Mengundurkan Diri' },
    { value: 'terminated', label: 'PHK' },
    { value: 'retired', label: 'Pensiun' },
];

const MOVEMENT_TYPES = [
    { value: 'mutation', label: 'Mutasi Departemen' },
    { value: 'transfer', label: 'Transfer Bagian' },
    { value: 'promotion', label: 'Promosi Jabatan' },
    { value: 'demotion', label: 'Demosi Jabatan' },
    { value: 'status_change', label: 'Perubahan Status Kerja' },
    { value: 'contract_renewal', label: 'Perpanjangan Kontrak' },
    { value: 'kartap_conversion', label: 'Pengangkatan Karyawan Tetap (PKWTT)' },
];

function statusClass(status: string): string {
    if (status === 'active') return 'bg-emerald-50 text-emerald-700 ring-emerald-600/20';
    if (status === 'probation') return 'bg-amber-50 text-amber-700 ring-amber-600/20';
    if (status === 'terminated' || status === 'suspended')
        return 'bg-red-50 text-red-700 ring-red-600/20';
    return 'bg-slate-100 text-slate-600 ring-slate-500/20';
}

export default function EmployeesIndex({
    canCreate,
    canUpdate,
    canRecordMovement,
    filters,
    stats,
    employees,
    departments,
    allDepartments,
    sections,
    positions,
    locations,
}: PageProps) {
    const formDepartments =
        allDepartments && allDepartments.length > 0 ? allDepartments : departments;
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;
    const masterlistReport =
        flash.masterlistReport && typeof flash.masterlistReport === 'object'
            ? (flash.masterlistReport as MasterlistReport)
            : null;
    const bulkProvisionReport =
        flash.bulkProvisionReport && typeof flash.bulkProvisionReport === 'object'
            ? (flash.bulkProvisionReport as BulkProvisionReport)
            : null;

    const [searchInput, setSearchInput] = useState(filters.search);
    const [busy, setBusy] = useState(false);

    // Modals
    const [showCreate, setShowCreate] = useState(false);
    const [editingEmp, setEditingEmp] = useState<EmployeeRow | null>(null);
    const [movingEmp, setMovingEmp] = useState<EmployeeRow | null>(null);
    const [showMasterlist, setShowMasterlist] = useState(false);
    const [showBulkProvision, setShowBulkProvision] = useState(false);
    const [bpDeptId, setBpDeptId] = useState<string>(
        filters.departmentId ? String(filters.departmentId) : '',
    );
    const [bpResetExisting, setBpResetExisting] = useState(false);
    const [bpConfirmReset, setBpConfirmReset] = useState(false);
    const [bpBusy, setBpBusy] = useState(false);

    // Create / Edit fields
    const [fCode, setFCode] = useState('');
    const [fNik, setFNik] = useState('');
    const [fName, setFName] = useState('');
    const [fGender, setFGender] = useState('L');
    const [fJoin, setFJoin] = useState('2026-11-01');
    const [fDeptId, setFDeptId] = useState<string>(departments[0] ? String(departments[0].id) : '');
    const [fSecId, setFSecId] = useState<string>('');
    const [fPosId, setFPosId] = useState<string>(positions[0] ? String(positions[0].id) : '');
    const [fLocId, setFLocId] = useState<string>(locations[0] ? String(locations[0].id) : '');
    const [fEmpType, setFEmpType] = useState('pkwt');
    const [fDutyKind, setFDutyKind] = useState('contract');
    const [fKk, setFKk] = useState('');
    const [fEdu, setFEdu] = useState('');
    const [fEmpStatus, setFEmpStatus] = useState('active');
    const [fContractEnd, setFContractEnd] = useState('');
    const [fSupId, setFSupId] = useState<number | null>(null);
    const [fSupLabel, setFSupLabel] = useState<string | null>(null);
    const [fEmail, setFEmail] = useState('');
    const [fPhone, setFPhone] = useState('');
    const [fNotes, setFNotes] = useState('');

    // Movement fields
    const [mType, setMType] = useState('mutation');
    const [mEffDate, setMEffDate] = useState('2026-12-01');
    const [mDeptId, setMDeptId] = useState('');
    const [mSecId, setMSecId] = useState('');
    const [mPosId, setMPosId] = useState('');
    const [mLocId, setMLocId] = useState('');
    const [mEmpType, setMEmpType] = useState('pkwt');
    const [mEmpStatus, setMEmpStatus] = useState('active');
    const [mSupId, setMSupId] = useState<number | null>(null);
    const [mSupLabel, setMSupLabel] = useState<string | null>(null);
    const [mDecree, setMDecree] = useState('');
    const [mReason, setMReason] = useState('');

    // Masterlist upload
    const [mlFile, setMlFile] = useState<File | null>(null);
    const [mlFileInputKey, setMlFileInputKey] = useState(0);
    const [mlIncludeExited, setMlIncludeExited] = useState(true);
    const [mlConfirmOverwrite, setMlConfirmOverwrite] = useState(false);
    const importProg = useImportProgress();

    function closeMasterlistModal() {
        setShowMasterlist(false);
        setMlFile(null);
        setMlConfirmOverwrite(false);
        setMlFileInputKey((k) => k + 1);
    }

    function visitEmployees(
        overrides: Record<string, string | number | null | undefined>,
        options?: { replace?: boolean },
    ) {
        const params: Record<string, string | number> = {};
        const q = overrides.search !== undefined ? overrides.search : searchInput;
        const d =
            overrides.department_id !== undefined ? overrides.department_id : filters.departmentId;
        const st = overrides.status !== undefined ? overrides.status : filters.status;
        const tp =
            overrides.employment_type !== undefined
                ? overrides.employment_type
                : filters.employmentType;
        const dk = overrides.duty_kind !== undefined ? overrides.duty_kind : filters.dutyKind;
        const pg = overrides.page !== undefined ? overrides.page : 1;

        if (q) params.search = String(q).trim();
        if (d) params.department_id = d;
        if (st) params.status = st;
        if (tp) params.employment_type = tp;
        if (dk) params.duty_kind = dk;
        if (Number(pg) > 1) params.page = Number(pg);

        router.get('/employees', params, {
            preserveState: true,
            preserveScroll: true,
            replace: options?.replace ?? false,
        });
    }

    useLiveSearch(searchInput, filters.search, (next) => {
        visitEmployees({ search: next, page: 1 }, { replace: true });
    });

    function openCreateModal() {
        const defaultDept = formDepartments[0] ? String(formDepartments[0].id) : '';
        const matchingPos = positions.find((p) => String(p.department_id) === defaultDept);
        setFCode('');
        setFNik('');
        setFKk('');
        setFEdu('');
        setFName('');
        setFGender('L');
        setFJoin('2026-11-01');
        setFDeptId(defaultDept);
        setFSecId('');
        setFPosId(matchingPos ? String(matchingPos.id) : positions[0] ? String(positions[0].id) : '');
        setFLocId(locations[0] ? String(locations[0].id) : '');
        setFEmpType('pkwt');
        setFDutyKind('contract');
        setFEmpStatus('active');
        setFContractEnd('');
        setFSupId(null);
        setFSupLabel(null);
        setFEmail('');
        setFPhone('');
        setFNotes('');
        setShowCreate(true);
    }

    function openEditModal(emp: EmployeeRow) {
        setFCode(emp.employee_code);
        setFNik(emp.nik ?? '');
        setFKk(emp.kk_number ?? '');
        setFEdu(emp.education_level ?? '');
        setFDutyKind(emp.duty_kind || 'contract');
        setFName(emp.full_name);
        setFGender(emp.gender);
        setFJoin(emp.join_date);
        setFEmail(emp.email ?? '');
        setFPhone(emp.phone ?? '');
        setFNotes(emp.notes ?? '');
        setEditingEmp(emp);
    }

    function openMovementModal(emp: EmployeeRow) {
        setMType('mutation');
        setMEffDate('2026-12-01');
        setMDeptId(String(emp.department_id));
        setMSecId(emp.section_id ? String(emp.section_id) : '');
        setMPosId(String(emp.position_id));
        setMLocId(String(emp.work_location_id));
        setMEmpType(emp.employment_type);
        setMEmpStatus(emp.employment_status);
        setMSupId(emp.supervisor_id);
        setMSupLabel(emp.supervisor_label);
        setMDecree('');
        setMReason('');
        setMovingEmp(emp);
    }

    function submitCreate(e: React.FormEvent) {
        e.preventDefault();
        setBusy(true);
        router.post(
            '/employees',
            {
                employee_code: fCode,
                nik: fNik,
                kk_number: fKk || null,
                education_level: fEdu || null,
                full_name: fName,
                gender: fGender,
                join_date: fJoin,
                department_id: Number(fDeptId),
                section_id: fSecId ? Number(fSecId) : null,
                position_id: Number(fPosId),
                work_location_id: Number(fLocId),
                employment_type: fEmpType,
                duty_kind: fDutyKind,
                employment_status: fEmpStatus,
                contract_start: fJoin,
                contract_end: fEmpType === 'pkwtt' ? null : fContractEnd || null,
                supervisor_id: fSupId,
                email: fEmail || null,
                phone: fPhone || null,
                notes: fNotes || null,
            },
            {
                preserveScroll: true,
                onFinish: () => setBusy(false),
                onSuccess: () => setShowCreate(false),
            },
        );
    }

    function submitEdit(e: React.FormEvent) {
        e.preventDefault();
        if (!editingEmp) return;
        setBusy(true);
        router.post(
            `/employees/${editingEmp.id}/profile`,
            {
                employee_code: fCode,
                nik: fNik,
                kk_number: fKk || null,
                education_level: fEdu || null,
                duty_kind: fDutyKind,
                full_name: fName,
                gender: fGender,
                join_date: fJoin,
                email: fEmail || null,
                phone: fPhone || null,
                notes: fNotes || null,
            },
            {
                preserveScroll: true,
                onFinish: () => setBusy(false),
                onSuccess: () => setEditingEmp(null),
            },
        );
    }

    function submitMovement(e: React.FormEvent) {
        e.preventDefault();
        if (!movingEmp) return;
        setBusy(true);
        router.post(
            `/employees/${movingEmp.id}/movements`,
            {
                movement_type: mType,
                effective_date: mEffDate,
                to_department_id: Number(mDeptId),
                to_section_id: mSecId ? Number(mSecId) : null,
                to_position_id: Number(mPosId),
                to_work_location_id: Number(mLocId),
                to_employment_status: mEmpStatus,
                to_employment_type: mEmpType,
                to_supervisor_id: mSupId,
                decree_number: mDecree || null,
                reason: mReason,
            },
            {
                preserveScroll: true,
                onFinish: () => setBusy(false),
                onSuccess: () => setMovingEmp(null),
            },
        );
    }

    function submitMasterlist(e: React.FormEvent) {
        e.preventDefault();
        if (!mlFile || busy) return;
        setBusy(true);
        const progressKey = importProg.start(
            'Mengimpor Masterlist Karyawan',
            `Mengunggah ${mlFile.name}...`,
        );
        router.post(
            '/employees/import-masterlist',
            {
                masterlist_file: mlFile,
                include_exited: mlIncludeExited,
                progress_key: progressKey,
                confirm_overwrite: mlConfirmOverwrite,
            },
            {
                forceFormData: true,
                preserveState: true,
                preserveScroll: true,
                onProgress: importProg.onUploadProgress,
                onFinish: () => {
                    setBusy(false);
                    importProg.finish();
                },
                onSuccess: () => {
                    setMlFile(null);
                    setMlConfirmOverwrite(false);
                    setMlFileInputKey((k) => k + 1);
                },
            },
        );
    }

    function submitBulkProvision(e: React.FormEvent) {
        e.preventDefault();
        if (bpBusy) return;
        setBpBusy(true);
        router.post(
            '/employees/bulk-provision',
            {
                department_id: bpDeptId ? Number(bpDeptId) : null,
                reset_existing: bpResetExisting,
                confirm_reset: bpConfirmReset,
            },
            {
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    setBpConfirmReset(false);
                },
                onFinish: () => setBpBusy(false),
            },
        );
    }

    const firstError = Object.values(errors)[0] ?? null;

    return (
        <>
            <Head title="Master Karyawan — EPMS | PT YoungHyun Star" />
            <div className="min-h-screen bg-slate-50 text-slate-900">
                <AppHeader active="employees" />

                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div className="flex items-center gap-2">
                            <h1 className="text-xl font-semibold text-slate-900">
                                Master Data Karyawan
                            </h1>
                            <InfoTooltip text="Direktori karyawan terpadu, pencatatan mutasi line/jabatan, kontrak kerja, dan impor Masterlist Excel HRD." />
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <Link
                                href="/employment-history"
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                Riwayat Mutasi
                            </Link>
                            {canUpdate && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setBpDeptId(
                                            filters.departmentId ? String(filters.departmentId) : '',
                                        );
                                        setBpResetExisting(false);
                                        setBpConfirmReset(false);
                                        setShowBulkProvision(true);
                                    }}
                                    className="rounded-lg border border-[#1E4D8C] bg-[#EEF4FC] px-3.5 py-2 text-xs font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                                >
                                    Generate Akun Massal
                                </button>
                            )}
                            {canCreate && (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => setShowMasterlist(true)}
                                        className="rounded-lg border border-indigo-600 bg-white px-3.5 py-2 text-xs font-semibold text-indigo-700 hover:bg-indigo-50 cursor-pointer"
                                    >
                                        Impor Masterlist (.xlsx)
                                    </button>
                                    <button
                                        type="button"
                                        onClick={openCreateModal}
                                        className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                                    >
                                        + Karyawan Baru
                                    </button>
                                </>
                            )}
                        </div>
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
                                Total Data
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums">
                                {stats.total}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                                Aktif / Percobaan
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums text-emerald-700">
                                {stats.active}
                            </p>
                            <p className="mt-0.5 text-[10px] font-mono text-slate-500">
                                Kontrak: {stats.duty_contract} · All-In: {stats.duty_all_in}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                                Kontrak (PKWT)
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums text-blue-700">
                                {stats.pkwt}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                                Karyawan Tetap (PKWTT)
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums text-indigo-700">
                                {stats.pkwtt}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                                Historis Keluar
                            </p>
                            <p className="mt-1 text-2xl font-semibold font-mono tabular-nums text-slate-600">
                                {stats.exited}
                            </p>
                        </div>
                    </div>

                    {/* Directory Table */}
                    <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
                        <div className="border-b border-slate-200 p-4 flex flex-wrap items-center gap-2">
                            <select
                                value={filters.departmentId ?? ''}
                                onChange={(e) =>
                                    visitEmployees({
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
                            <select
                                value={filters.status ?? ''}
                                onChange={(e) =>
                                    visitEmployees({ status: e.target.value || null, page: 1 })
                                }
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs bg-white"
                            >
                                <option value="">Semua Status</option>
                                {EMP_STATUSES.map((s) => (
                                    <option key={s.value} value={s.value}>
                                        {s.label}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={filters.employmentType ?? ''}
                                onChange={(e) =>
                                    visitEmployees({
                                        employment_type: e.target.value || null,
                                        page: 1,
                                    })
                                }
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs bg-white"
                            >
                                <option value="">Semua Hubungan Kerja</option>
                                {EMP_TYPES.map((t) => (
                                    <option key={t.value} value={t.value}>
                                        {t.label}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={filters.dutyKind ?? ''}
                                onChange={(e) =>
                                    visitEmployees({
                                        duty_kind: e.target.value || null,
                                        page: 1,
                                    })
                                }
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs bg-white"
                            >
                                <option value="">Semua Duty Kind</option>
                                {DUTY_KINDS.map((dk) => (
                                    <option key={dk.value} value={dk.value}>
                                        {dk.label}
                                    </option>
                                ))}
                            </select>

                            <div className="relative flex items-center ml-auto">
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
                                            visitEmployees(
                                                { search: '', page: 1 },
                                                { replace: true },
                                            );
                                        }}
                                        aria-label="Hapus pencarian"
                                        className="absolute right-2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                    </button>
                                )}
                            </div>
                        </div>

                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-4 py-3">Karyawan</th>
                                        <th className="px-4 py-3">Departemen &amp; Jabatan</th>
                                        <th className="px-4 py-3">Hubungan Kerja &amp; Duty</th>
                                        <th className="px-4 py-3">Tgl Masuk</th>
                                        <th className="px-4 py-3">Status</th>
                                        {(canUpdate || canRecordMovement) && (
                                            <th className="px-4 py-3 text-right">Aksi</th>
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {employees.rows.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={6}
                                                className="px-4 py-8 text-center text-slate-500"
                                            >
                                                Tidak ada data karyawan sesuai filter.
                                            </td>
                                        </tr>
                                    ) : (
                                        employees.rows.map((emp) => (
                                            <tr key={emp.id} className="hover:bg-slate-50/70">
                                                <td className="px-4 py-2.5">
                                                    <Link
                                                        href={`/employees/${emp.id}`}
                                                        className="font-semibold text-slate-900 hover:text-blue-700 hover:underline block"
                                                    >
                                                        {emp.full_name}
                                                    </Link>
                                                    <p className="text-[11px] font-mono text-slate-500">
                                                        {emp.employee_code} · {emp.gender}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <p className="font-medium text-slate-800">
                                                        {emp.department_name}
                                                    </p>
                                                    <p className="text-[11px] text-slate-500">
                                                        {emp.position_name}
                                                        {emp.section_name
                                                            ? ` · ${emp.section_name}`
                                                            : ''}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <span className="font-medium text-slate-800">
                                                            {emp.employment_type_label}
                                                        </span>
                                                        <span
                                                            className={`inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold ring-1 ring-inset ${
                                                                emp.duty_kind === 'all_in'
                                                                    ? 'bg-indigo-50 text-indigo-700 ring-indigo-600/20'
                                                                    : 'bg-slate-100 text-slate-700 ring-slate-500/20'
                                                            }`}
                                                        >
                                                            {emp.duty_kind === 'all_in'
                                                                ? 'All-In (Non-Lembur)'
                                                                : 'Kontrak (Lembur)'}
                                                        </span>
                                                    </div>
                                                    {emp.contract_end && (
                                                        <p className="text-[11px] font-mono text-slate-500">
                                                            s/d {emp.contract_end}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-4 py-2.5 font-mono text-slate-600">
                                                    {emp.join_date}
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <span
                                                        className={`inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ${statusClass(emp.employment_status)}`}
                                                    >
                                                        {emp.employment_status_label}
                                                    </span>
                                                </td>
                                                {(canUpdate || canRecordMovement) && (
                                                    <td className="px-4 py-2.5 text-right space-x-2">
                                                        {canUpdate && (
                                                            <button
                                                                type="button"
                                                                onClick={() => openEditModal(emp)}
                                                                className="text-indigo-600 hover:underline font-medium cursor-pointer"
                                                            >
                                                                Biodata
                                                            </button>
                                                        )}
                                                        {canRecordMovement && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    openMovementModal(emp)
                                                                }
                                                                className="text-emerald-700 hover:underline font-medium cursor-pointer"
                                                            >
                                                                Mutasi
                                                            </button>
                                                        )}
                                                    </td>
                                                )}
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>

                        {employees.total > 0 && (
                            <div className="border-t border-slate-200 px-4 py-3 flex items-center justify-between text-xs text-slate-600">
                                <span>
                                    Halaman <strong className="font-mono">{employees.page}</strong>{' '}
                                    dari{' '}
                                    <strong className="font-mono">{employees.last_page}</strong> (
                                    {employees.total} karyawan)
                                </span>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        disabled={employees.page <= 1}
                                        onClick={() =>
                                            visitEmployees({ page: employees.page - 1 })
                                        }
                                        className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-medium hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                    >
                                        Sebelumnya
                                    </button>
                                    <button
                                        type="button"
                                        disabled={employees.page >= employees.last_page}
                                        onClick={() =>
                                            visitEmployees({ page: employees.page + 1 })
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

            {/* Create Employee Modal */}
            <Modal
                open={showCreate}
                onClose={() => setShowCreate(false)}
                preventClose={busy}
                size="lg"
                title="Daftarkan Karyawan Baru"
                subtitle="NIK Karyawan, No. KTP, dan penempatan awal wajib diisi."
            >
                <form onSubmit={submitCreate} className="space-y-3.5">
                            {firstError && (
                                <p className="rounded-lg bg-red-50 border border-red-200 p-2.5 text-red-800">
                                    {firstError}
                                </p>
                            )}
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        NIK Karyawan (ID) *
                                    </label>
                                    <input
                                        required
                                        type="text"
                                        value={fCode}
                                        onChange={(e) => setFCode(e.target.value)}
                                        placeholder="YHS16500"
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono uppercase"
                                    />
                                </div>
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        No. KTP *
                                    </label>
                                    <input
                                        required
                                        type="text"
                                        value={fNik}
                                        onChange={(e) => setFNik(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                    />
                                </div>
                            </div>

                            <div className="grid grid-cols-3 gap-3">
                                <div className="col-span-2">
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Nama Lengkap *
                                    </label>
                                    <input
                                        required
                                        type="text"
                                        value={fName}
                                        onChange={(e) => setFName(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                    />
                                </div>
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Gender *
                                    </label>
                                    <select
                                        value={fGender}
                                        onChange={(e) => setFGender(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                    >
                                        <option value="L">Laki-laki (L)</option>
                                        <option value="P">Perempuan (P)</option>
                                    </select>
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Departemen *
                                    </label>
                                    <select
                                        required
                                        value={fDeptId}
                                        onChange={(e) => {
                                            setFDeptId(e.target.value);
                                            const pos = positions.find(
                                                (p) => String(p.department_id) === e.target.value,
                                            );
                                            if (pos) setFPosId(String(pos.id));
                                        }}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                    >
                                        {formDepartments.map((d) => (
                                            <option key={d.id} value={d.id}>
                                                {d.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Jabatan *
                                    </label>
                                    <select
                                        required
                                        value={fPosId}
                                        onChange={(e) => setFPosId(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                    >
                                        {positions
                                            .filter(
                                                (p) =>
                                                    !fDeptId ||
                                                    String(p.department_id) === fDeptId,
                                            )
                                            .map((p) => (
                                                <option key={p.id} value={p.id}>
                                                    {p.name}
                                                </option>
                                            ))}
                                    </select>
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Lokasi Kerja *
                                    </label>
                                    <select
                                        required
                                        value={fLocId}
                                        onChange={(e) => setFLocId(e.target.value)}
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
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Tanggal Masuk *
                                    </label>
                                    <input
                                        required
                                        type="date"
                                        value={fJoin}
                                        onChange={(e) => setFJoin(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                    />
                                </div>
                            </div>

                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Hubungan Kerja *
                                    </label>
                                    <select
                                        value={fEmpType}
                                        onChange={(e) => setFEmpType(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                    >
                                        {EMP_TYPES.map((t) => (
                                            <option key={t.value} value={t.value}>
                                                {t.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Duty Kind (Lembur) *
                                    </label>
                                    <select
                                        value={fDutyKind}
                                        onChange={(e) => setFDutyKind(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                    >
                                        {DUTY_KINDS.map((dk) => (
                                            <option key={dk.value} value={dk.value}>
                                                {dk.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Status Kerja
                                    </label>
                                    <select
                                        value={fEmpStatus}
                                        onChange={(e) => setFEmpStatus(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                    >
                                        {EMP_STATUSES.map((s) => (
                                            <option key={s.value} value={s.value}>
                                                {s.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Akhir Kontrak
                                    </label>
                                    <input
                                        type="date"
                                        disabled={fEmpType === 'pkwtt'}
                                        value={fEmpType === 'pkwtt' ? '' : fContractEnd}
                                        onChange={(e) => setFContractEnd(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 disabled:bg-slate-100"
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        No. KK (Opsional)
                                    </label>
                                    <input
                                        type="text"
                                        value={fKk}
                                        onChange={(e) => setFKk(e.target.value)}
                                        placeholder="16 digit No. KK"
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Pendidikan Terakhir
                                    </label>
                                    <input
                                        type="text"
                                        value={fEdu}
                                        onChange={(e) => setFEdu(e.target.value)}
                                        placeholder="SD / SLTP / SMA / D3 / S1"
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                    />
                                </div>
                            </div>

                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Atasan Langsung (Opsional)
                                </label>
                                <EmployeePicker
                                    value={fSupId}
                                    selectedLabel={fSupLabel}
                                    onChange={(id, lbl) => {
                                        setFSupId(id);
                                        setFSupLabel(lbl);
                                    }}
                                />
                            </div>

                            <div className="epms-modal-footer">
                                <button
                                    type="button"
                                    onClick={() => setShowCreate(false)}
                                    className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={busy}
                                    className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                                >
                                    {busy ? 'Menyimpan...' : 'Simpan Karyawan'}
                                </button>
                            </div>
                        </form>
            </Modal>

            {/* Edit Biodata Modal (non-structural only) */}
            <Modal
                open={editingEmp !== null}
                onClose={() => setEditingEmp(null)}
                preventClose={busy}
                size="sm"
                title={editingEmp ? `Ubah Biodata — ${editingEmp.full_name}` : ''}
                subtitle="Perubahan Departemen/Jabatan/Status wajib melalui menu Mutasi."
            >
                {editingEmp && (
                    <form onSubmit={submitEdit} className="space-y-3.5">
                        {firstError && (
                            <p className="rounded-lg bg-red-50 border border-red-200 p-2.5 text-red-800">
                                {firstError}
                            </p>
                        )}
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    NIK Karyawan *
                                </label>
                                <input
                                    required
                                    type="text"
                                    value={fCode}
                                    onChange={(e) => setFCode(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono uppercase"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    No. KTP *
                                </label>
                                <input
                                    required
                                    type="text"
                                    value={fNik}
                                    onChange={(e) => setFNik(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    No. KK
                                </label>
                                <input
                                    type="text"
                                    value={fKk}
                                    onChange={(e) => setFKk(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Pendidikan Terakhir
                                </label>
                                <input
                                    type="text"
                                    value={fEdu}
                                    onChange={(e) => setFEdu(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium text-slate-700 mb-1">
                                Nama Lengkap *
                            </label>
                            <input
                                required
                                type="text"
                                value={fName}
                                onChange={(e) => setFName(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Gender
                                </label>
                                <select
                                    value={fGender}
                                    onChange={(e) => setFGender(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    <option value="L">Laki-laki (L)</option>
                                    <option value="P">Perempuan (P)</option>
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Tanggal Masuk *
                                </label>
                                <input
                                    required
                                    type="date"
                                    value={fJoin}
                                    onChange={(e) => setFJoin(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Duty Kind *
                                </label>
                                <select
                                    value={fDutyKind}
                                    onChange={(e) => setFDutyKind(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    {DUTY_KINDS.map((dk) => (
                                        <option key={dk.value} value={dk.value}>
                                            {dk.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Email
                                </label>
                                <input
                                    type="email"
                                    value={fEmail}
                                    onChange={(e) => setFEmail(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Telepon
                                </label>
                                <input
                                    type="text"
                                    value={fPhone}
                                    onChange={(e) => setFPhone(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium text-slate-700 mb-1">
                                Catatan
                            </label>
                            <textarea
                                rows={2}
                                value={fNotes}
                                onChange={(e) => setFNotes(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setEditingEmp(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={busy}
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                            >
                                {busy ? 'Menyimpan...' : 'Simpan Biodata'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* Record Movement Modal */}
            <Modal
                open={movingEmp !== null}
                onClose={() => setMovingEmp(null)}
                preventClose={busy}
                size="lg"
                title={
                    movingEmp
                        ? `Catat Mutasi Resmi — ${movingEmp.full_name} (${movingEmp.employee_code})`
                        : ''
                }
                subtitle="Histori lama ditutup otomatis untuk menjaga akurasi KPI historis."
            >
                {movingEmp && (
                    <form onSubmit={submitMovement} className="space-y-3.5">
                        {firstError && (
                            <p className="rounded-lg bg-red-50 border border-red-200 p-2.5 text-red-800">
                                {firstError}
                            </p>
                        )}
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Jenis Mutasi *
                                </label>
                                <select
                                    value={mType}
                                    onChange={(e) => setMType(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    {MOVEMENT_TYPES.map((t) => (
                                        <option key={t.value} value={t.value}>
                                            {t.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Tanggal Efektif *
                                </label>
                                <input
                                    required
                                    type="date"
                                    value={mEffDate}
                                    onChange={(e) => setMEffDate(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Departemen Tujuan *
                                </label>
                                <select
                                    value={mDeptId}
                                    onChange={(e) => {
                                        setMDeptId(e.target.value);
                                        setMSecId('');
                                        const pos = positions.find(
                                            (p) => String(p.department_id) === e.target.value,
                                        );
                                        if (pos) setMPosId(String(pos.id));
                                    }}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    {formDepartments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Jabatan Tujuan *
                                </label>
                                <select
                                    value={mPosId}
                                    onChange={(e) => setMPosId(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    {positions
                                        .filter(
                                            (p) =>
                                                !mDeptId ||
                                                String(p.department_id) === mDeptId,
                                        )
                                        .map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.name}
                                            </option>
                                        ))}
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Hubungan Kerja
                                </label>
                                <select
                                    value={mEmpType}
                                    onChange={(e) => setMEmpType(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    {EMP_TYPES.map((t) => (
                                        <option key={t.value} value={t.value}>
                                            {t.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Status Kerja
                                </label>
                                <select
                                    value={mEmpStatus}
                                    onChange={(e) => setMEmpStatus(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    {EMP_STATUSES.map((s) => (
                                        <option key={s.value} value={s.value}>
                                            {s.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    No. SK / Referensi
                                </label>
                                <input
                                    type="text"
                                    value={mDecree}
                                    onChange={(e) => setMDecree(e.target.value)}
                                    placeholder="SK-MUT-2026-001"
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                        </div>

                        <div>
                            <label className="block font-medium text-slate-700 mb-1">
                                Atasan Baru (Opsional)
                            </label>
                            <EmployeePicker
                                value={mSupId}
                                selectedLabel={mSupLabel}
                                excludeId={movingEmp.id}
                                onChange={(id, lbl) => {
                                    setMSupId(id);
                                    setMSupLabel(lbl);
                                }}
                            />
                        </div>

                        <div>
                            <label className="block font-medium text-slate-700 mb-1">
                                Alasan Resmi (Audit Trail) *
                            </label>
                            <textarea
                                required
                                minLength={5}
                                rows={2}
                                value={mReason}
                                onChange={(e) => setMReason(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>

                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setMovingEmp(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={busy}
                                className="rounded-lg bg-emerald-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50 cursor-pointer"
                            >
                                {busy ? 'Menyimpan...' : 'Catat Mutasi'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* Masterlist Excel Import Modal */}
            <Modal
                open={showMasterlist}
                onClose={closeMasterlistModal}
                preventClose={busy}
                size="md"
                title="Impor Masterlist Karyawan (.xlsx / .xls)"
                subtitle="Idempoten — membuat departemen/jabatan otomatis dan memperbarui data karyawan yang ada."
            >
                <form onSubmit={submitMasterlist} className="space-y-4">
                    <p className="text-slate-600">
                        Membaca sheet <code className="font-mono">ALL</code> (atau sheet pertama)
                        berformat Masterlist PT YoungHyun Star.
                    </p>

                    <div>
                        <input
                            key={mlFileInputKey}
                            type="file"
                            accept=".xlsx,.xls"
                            onChange={(e) => setMlFile(e.target.files?.[0] ?? null)}
                            className="block w-full text-xs text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-[#EEF4FC] file:px-3 file:py-2 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                        />
                        {errors.masterlist_file && (
                            <p className="mt-1.5 text-red-600">{errors.masterlist_file}</p>
                        )}
                    </div>

                    <label className="flex items-center gap-2 text-slate-700 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={mlIncludeExited}
                            onChange={(e) => setMlIncludeExited(e.target.checked)}
                        />
                        <span>Sertakan karyawan historis keluar (Resign/PHK/Pensiun)</span>
                    </label>

                    <div>
                        <label className="flex items-start gap-2 text-xs text-amber-800 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={mlConfirmOverwrite}
                                onChange={(e) => setMlConfirmOverwrite(e.target.checked)}
                                className="mt-0.5 rounded border-slate-300"
                            />
                            <span>Konfirmasi timpa data karyawan yang sudah ada</span>
                        </label>
                        {errors.confirm_overwrite && (
                            <p className="mt-1 text-xs text-red-600">{errors.confirm_overwrite}</p>
                        )}
                    </div>

                    {masterlistReport && (
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-3 space-y-1 font-mono text-xs">
                            <p className="font-semibold text-emerald-900">
                                Hasil Impor Terakhir ({masterlistReport.total_read} baris)
                            </p>
                            <p className="text-emerald-800">
                                Baru: {masterlistReport.created} · Diperbarui:{' '}
                                {masterlistReport.updated} · Dilewati: {masterlistReport.skipped}
                            </p>
                            <p className="text-emerald-800">
                                Aktif: {masterlistReport.active_imported} · Keluar:{' '}
                                {masterlistReport.exited_imported} · Dept/Jabatan Baru:{' '}
                                {masterlistReport.sections_created}/
                                {masterlistReport.positions_created}
                            </p>
                        </div>
                    )}

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={closeMasterlistModal}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={!mlFile || busy}
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                        >
                            {busy ? 'Mengimpor...' : 'Jalankan Impor Masterlist'}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* Bulk Account Provisioning Modal */}
            <Modal
                open={showBulkProvision}
                onClose={() => !bpBusy && setShowBulkProvision(false)}
                preventClose={bpBusy}
                size="md"
                title="Generate Akun Portal Karyawan Massal"
                subtitle="Buat akun login NIK & kata sandi sementara secara otomatis, lalu unduh rekap Excel (.xlsx) untuk dibagikan HRD."
            >
                <form onSubmit={submitBulkProvision} className="space-y-4 text-xs">
                    <div>
                        <label className="block font-medium text-slate-700 mb-1">
                            Target Departemen / Line
                        </label>
                        <select
                            value={bpDeptId}
                            onChange={(e) => setBpDeptId(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                        >
                            <option value="">Semua Departemen Aktif</option>
                            {departments.map((d) => (
                                <option key={d.id} value={d.id}>
                                    {d.name} ({d.code})
                                </option>
                            ))}
                        </select>
                    </div>

                    <div className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2.5 text-[11px] text-slate-600 space-y-1">
                        <p>
                            • Secara default hanya karyawan aktif yang <strong>belum punya akun</strong>{' '}
                            yang akan dibuatkan akun baru (peran <code>Employee</code>).
                        </p>
                        <p>
                            • Akun manajemen / admin (Super Admin, HRD, SPV, dll.) selalu dilindungi dan
                            tidak pernah direset massal.
                        </p>
                    </div>

                    <label className="flex items-start gap-2 text-xs text-slate-700 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={bpResetExisting}
                            onChange={(e) => {
                                setBpResetExisting(e.target.checked);
                                if (!e.target.checked) setBpConfirmReset(false);
                            }}
                            className="mt-0.5 rounded border-slate-300"
                        />
                        <span>Reset ulang kata sandi karyawan yang sudah memiliki akun portal</span>
                    </label>

                    {bpResetExisting && (
                        <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 space-y-2">
                            <label className="flex items-start gap-2 text-xs text-amber-900 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={bpConfirmReset}
                                    onChange={(e) => setBpConfirmReset(e.target.checked)}
                                    className="mt-0.5 rounded border-amber-400"
                                />
                                <span>
                                    Saya mengonfirmasi reset ulang kata sandi akun karyawan yang sudah
                                    ada (karyawan wajib mengganti sandi saat login berikutnya).
                                </span>
                            </label>
                            {errors.confirm_reset && (
                                <p className="text-red-600">{errors.confirm_reset}</p>
                            )}
                        </div>
                    )}

                    {bulkProvisionReport && (
                        <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3.5 space-y-2.5">
                            <div className="space-y-1 text-emerald-900">
                                <p className="font-semibold">
                                    Hasil Generate Akun ({bulkProvisionReport.dept_label})
                                </p>
                                <p className="font-mono text-[11px] text-emerald-800">
                                    Baru: {bulkProvisionReport.created_count} · Reset:{' '}
                                    {bulkProvisionReport.reset_count} · Sudah Ada (dilewati):{' '}
                                    {bulkProvisionReport.skipped_existing}
                                    {bulkProvisionReport.skipped_privileged > 0
                                        ? ` · Admin dilindungi: ${bulkProvisionReport.skipped_privileged}`
                                        : ''}
                                </p>
                            </div>
                            {bulkProvisionReport.token && bulkProvisionReport.total_generated > 0 && (
                                <a
                                    href={`/employees/bulk-provision/${bulkProvisionReport.token}/xlsx`}
                                    className="inline-flex w-full items-center justify-center rounded-lg bg-emerald-700 px-3.5 py-2 text-xs font-semibold text-white hover:bg-emerald-800"
                                >
                                    Unduh Rekap NIK &amp; Kata Sandi Sementara (.xlsx) —{' '}
                                    {bulkProvisionReport.total_generated} akun
                                </a>
                            )}
                        </div>
                    )}

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            disabled={bpBusy}
                            onClick={() => setShowBulkProvision(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Tutup
                        </button>
                        <button
                            type="submit"
                            disabled={bpBusy || (bpResetExisting && !bpConfirmReset)}
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                        >
                            {bpBusy ? 'Memproses Akun...' : 'Generate Akun Sekarang'}
                        </button>
                    </div>
                </form>
            </Modal>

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
