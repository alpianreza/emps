import { Head, Link, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

import AppHeader from '../../components/AppHeader';
import Modal from '../../components/Modal';

interface SimpleOption {
    id: number;
    code: string;
    name: string;
    department_id: number | null;
}

interface PeriodOpt {
    id: number;
    code: string;
    name: string;
    start_date: string;
    end_date: string;
}

interface EmployeeDetail {
    id: number;
    employee_code: string;
    full_name: string;
    gender: string;
    join_date: string;
    tenure_label: string;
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
    education_level: string | null;
    employment_status: string;
    employment_status_label: string;
    contract_start: string | null;
    contract_end: string | null;
    email: string | null;
    phone: string | null;
    notes: string | null;
}

interface MovementRow {
    id: number;
    movement_type: string;
    movement_type_label: string;
    effective_date: string;
    end_date: string | null;
    from_department: string;
    to_department: string;
    from_position: string;
    to_position: string;
    to_employment_type_label: string;
    to_employment_status_label: string;
    decree_number: string | null;
    reason: string;
}

interface ContractRow {
    id: number;
    contract_number: string;
    contract_type: string;
    contract_type_label: string;
    start_date: string;
    end_date: string | null;
    status: string;
    status_label: string;
    has_file: boolean;
    notes: string | null;
}

interface DocumentRow {
    id: number;
    document_type: string;
    document_type_label: string;
    title: string;
    document_number: string | null;
    original_filename: string;
    file_size: number;
    has_file: boolean;
    issued_date: string | null;
    expiry_date: string | null;
    notes: string | null;
}

interface HistoricalSummary {
    has_history: boolean;
    years_count: number;
    cumulative_score: string | null;
    trend_direction: string;
    trend_delta: string | null;
    weighting_scheme_label: string;
}

interface IndicatorBreakdown {
    code: string;
    name: string;
    weight_pct: string;
    score: string | null;
    weighted_score: string | null;
    detail: string;
}

interface LiveModuleEval {
    key: 'hrd' | 'production' | 'qc' | 'ie' | 'hse' | 'five_s';
    label: string;
    is_complete: boolean;
    status: string;
    total_score: string | null;
    profile_code: string | null;
    missing_reasons: string[];
    indicators: IndicatorBreakdown[];
}

interface LiveAssessments {
    mode: 'period' | 'month';
    month: string;
    label: string;
    start_date: string;
    end_date: string;
    complete_modules: number;
    total_modules: number;
    modules: LiveModuleEval[];
}

interface PeriodHistoryRow {
    period_id: number;
    period_code: string;
    period_name: string;
    completeness_status: string;
    final_score: string | null;
    hrd: string | null;
    production: string | null;
    qc: string | null;
    ie: string | null;
    hse: string | null;
    five_s: string | null;
}

interface SkillRow {
    id: number;
    code: string;
    name: string;
    skill_type: string;
    current_level: number;
    current_score: string;
    last_assessed_at: string | null;
}

interface TrainingRow {
    id: number;
    training_code: string;
    training_name: string;
    category_label: string;
    training_tier: string;
    training_tier_label: string;
    scheduled_date: string;
    completed_date: string | null;
    completion_status: string;
    completion_status_label: string;
    score: string | null;
}

interface DisciplinaryRow {
    id: number;
    letter_type: string;
    letter_type_label: string;
    letter_number: string;
    issued_date: string;
    valid_until: string | null;
    violation_category: string;
    status: string;
}

interface PkwttRecommendation {
    period_code: string;
    period_name: string;
    cumulative_score: string | null;
    score_category_label: string;
    eligibility_passed: boolean;
    system_recommendation_label: string;
    management_decision: string;
    management_decision_label: string;
    decree_number: string | null;
}

interface PageProps {
    employee: EmployeeDetail | null;
    isSelfRoute: boolean;
    activeTab: 'info' | 'movements' | 'contracts' | 'documents' | 'performance';
    lookupDate: string;
    periods: PeriodOpt[];
    selectedPeriodId: number | null;
    dossier: {
        movements: MovementRow[];
        contracts: ContractRow[];
        documents: DocumentRow[];
        periodResult: {
            completeness_status: string;
            final_score: string | null;
            hrd: string | null;
            production: string | null;
            qc: string | null;
            ie: string | null;
            hse: string | null;
            five_s: string | null;
        } | null;
        historical: HistoricalSummary;
        liveAssessments?: LiveAssessments;
        periodHistory?: PeriodHistoryRow[];
        skills?: SkillRow[];
        trainings?: TrainingRow[];
        disciplinary?: DisciplinaryRow[];
        pkwttRecommendation?: PkwttRecommendation | null;
    } | null;
    historicalAssignment: {
        effective_date: string;
        department_name: string;
        section_name: string | null;
        position_name: string;
        movement_type: string;
    } | null;
    departments: SimpleOption[];
    sections: SimpleOption[];
    positions: SimpleOption[];
    workLocations: SimpleOption[];
    canUpdate: boolean;
    canRecordMovement: boolean;
    canManageContracts: boolean;
    canManageDocuments: boolean;
    hasUserAccount: boolean;
    userAccountLogin: string | null;
    flash?: {
        toast?: string;
        provisionedCredentials?: {
            nik_login: string;
            plain_password: string;
            recipient_email: string | null;
        };
    };
    errors: Record<string, string>;
    [key: string]: unknown;
}

export default function EmployeeShow() {
    const page = usePage<PageProps>();
    const props = page.props;
    const flash = ((page.flash ?? props.flash ?? {}) as NonNullable<PageProps['flash']>);
    const emp = props.employee;

    const [tab, setTab] = useState(props.activeTab);
    const [lookupDate, setLookupDate] = useState(props.lookupDate);
    const [showAllIndicators, setShowAllIndicators] = useState(true);
    const [expandedModules, setExpandedModules] = useState<Record<string, boolean>>({});

    // Modals state
    const [showContractModal, setShowContractModal] = useState(false);
    const [cNumber, setCNumber] = useState('');
    const [cType, setCType] = useState('pkwt_2');
    const [cStart, setCStart] = useState(props.lookupDate);
    const [cEnd, setCEnd] = useState('');
    const [cStatus, setCStatus] = useState('active');
    const [cNotes, setCNotes] = useState('');
    const [cFile, setCFile] = useState<File | null>(null);

    const [showDocModal, setShowDocModal] = useState(false);
    const [dType, setDType] = useState('ktp');
    const [dTitle, setDTitle] = useState('');
    const [dNum, setDNum] = useState('');
    const [dIssued, setDIssued] = useState('');
    const [dExpiry, setDExpiry] = useState('');
    const [dNotes, setDNotes] = useState('');
    const [dFile, setDFile] = useState<File | null>(null);

    const [deletingDocId, setDeletingDocId] = useState<number | null>(null);
    const [deleteReason, setDeleteReason] = useState('');

    const [showProvisionModal, setShowProvisionModal] = useState(false);
    const [sendEmail, setSendEmail] = useState(Boolean(emp?.email));
    const [busy, setBusy] = useState(false);

    if (!emp || !props.dossier) {
        return (
            <div className="min-h-screen bg-slate-50 text-slate-900">
                <Head title="Profil Karyawan — EPMS" />
                <AppHeader active="profile" />
                <main className="max-w-3xl mx-auto px-4 py-12">
                    <div className="bg-white rounded-xl border border-slate-200 p-8 text-center space-y-2">
                        <h1 className="text-lg font-semibold text-slate-900">
                            Profil Karyawan Belum Tertaut
                        </h1>
                        <p className="text-xs text-slate-500">
                            Akun pengguna Anda belum ditautkan ke data karyawan master. Hubungi HRD
                            untuk menautkan akun ke NIK Karyawan Anda.
                        </p>
                    </div>
                </main>
            </div>
        );
    }

    const baseRoute = props.isSelfRoute ? '/my-profile' : `/employees/${emp.id}`;

    function selectTab(nextTab: PageProps['activeTab']) {
        setTab(nextTab);
        if (typeof window !== 'undefined') {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', nextTab);
            window.history.replaceState(window.history.state, '', url.toString());
        }
    }

    function reloadParams(next: {
        tab?: PageProps['activeTab'];
        lookup_date?: string;
        period_id?: number | null;
        month?: string | null;
    }) {
        const params: Record<string, string | number> = {
            tab: next.tab ?? tab,
            lookup_date: next.lookup_date ?? lookupDate,
        };
        const pid = next.period_id !== undefined ? next.period_id : props.selectedPeriodId;
        if (pid) params.period_id = pid;
        if (next.month) params.month = next.month;

        router.get(baseRoute, params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }

    function submitContract(e: FormEvent) {
        e.preventDefault();
        if (!emp) return;
        setBusy(true);
        router.post(
            `/employees/${emp.id}/contracts`,
            {
                contract_number: cNumber,
                contract_type: cType,
                contract_start_date: cStart,
                contract_end_date: cType === 'pkwtt' ? '' : cEnd,
                contract_status: cStatus,
                contract_notes: cNotes,
                contract_file: cFile,
            },
            {
                forceFormData: true,
                onSuccess: () => {
                    setShowContractModal(false);
                    setCNumber('');
                    setCFile(null);
                    setTab('contracts');
                },
                onFinish: () => setBusy(false),
            },
        );
    }

    function submitDocument(e: FormEvent) {
        e.preventDefault();
        if (!emp || !dFile) return;
        setBusy(true);
        router.post(
            `/employees/${emp.id}/documents`,
            {
                doc_type: dType,
                doc_title: dTitle,
                doc_number: dNum,
                doc_issued_date: dIssued,
                doc_expiry_date: dExpiry,
                doc_notes: dNotes,
                doc_file: dFile,
            },
            {
                forceFormData: true,
                onSuccess: () => {
                    setShowDocModal(false);
                    setDTitle('');
                    setDNum('');
                    setDFile(null);
                    setTab('documents');
                },
                onFinish: () => setBusy(false),
            },
        );
    }

    function submitDeleteDoc(e: FormEvent) {
        e.preventDefault();
        if (!emp || !deletingDocId) return;
        setBusy(true);
        router.post(
            `/employees/${emp.id}/documents/${deletingDocId}/delete`,
            { reason: deleteReason },
            {
                onSuccess: () => {
                    setDeletingDocId(null);
                    setDeleteReason('');
                },
                onFinish: () => setBusy(false),
            },
        );
    }

    function submitProvision(e: FormEvent) {
        e.preventDefault();
        if (!emp) return;
        setBusy(true);
        router.post(
            `/employees/${emp.id}/provision-account`,
            { send_email: sendEmail },
            {
                onSuccess: () => setShowProvisionModal(false),
                onFinish: () => setBusy(false),
            },
        );
    }

    const live = props.dossier.liveAssessments;
    const periodHistory = props.dossier.periodHistory ?? [];
    const skills = props.dossier.skills ?? [];
    const trainings = props.dossier.trainings ?? [];
    const disciplinary = props.dossier.disciplinary ?? [];
    const pkwttRec = props.dossier.pkwttRecommendation ?? null;
    const pr = props.dossier.periodResult;

    const tabs = [
        { id: 'info' as const, label: 'Informasi & Penempatan' },
        {
            id: 'performance' as const,
            label: live
                ? `Semua Penilaian (${live.complete_modules}/${live.total_modules})`
                : 'Semua Penilaian',
        },
        { id: 'contracts' as const, label: `Kontrak (${props.dossier.contracts.length})` },
        { id: 'documents' as const, label: `Dokumen (${props.dossier.documents.length})` },
        { id: 'movements' as const, label: `Mutasi (${props.dossier.movements.length})` },
    ];

    function isModuleExpanded(key: string) {
        if (expandedModules[key] !== undefined) return expandedModules[key];
        return showAllIndicators;
    }

    function toggleModule(key: string) {
        setExpandedModules((prev) => ({
            ...prev,
            [key]: !(prev[key] !== undefined ? prev[key] : showAllIndicators),
        }));
    }

    function toggleAllModules() {
        const next = !showAllIndicators;
        setShowAllIndicators(next);
        setExpandedModules({});
    }

    function tierBadgeClass(tier: string) {
        if (tier === 'certification') return 'bg-blue-50 text-[#1E4D8C] ring-blue-200';
        if (tier === 'mandatory') return 'bg-amber-50 text-amber-800 ring-amber-200';
        return 'bg-slate-100 text-slate-700 ring-slate-200';
    }

    return (
        <div className="min-h-screen bg-[#F6F7F9] text-slate-900">
            <Head title={`${emp.full_name} — EPMS`} />
            <AppHeader active={props.isSelfRoute ? 'profile' : 'employees'} />

            <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
                {!props.isSelfRoute && (
                    <div>
                        <Link
                            href="/employees"
                            className="text-xs font-medium text-slate-500 hover:text-slate-800"
                        >
                            &larr; Kembali ke Master Karyawan
                        </Link>
                    </div>
                )}

                {flash.toast && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">
                        {flash.toast}
                    </div>
                )}

                {flash.provisionedCredentials && (
                    <div className="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-xs text-blue-900 space-y-1">
                        <p className="font-semibold">Kredensial Login Karyawan Baru / Ter-reset</p>
                        <p className="font-mono">
                            NIK Login: <strong>{flash.provisionedCredentials.nik_login}</strong>{' '}
                            | Kata Sandi Sementara:{' '}
                            <strong>{flash.provisionedCredentials.plain_password}</strong>
                        </p>
                    </div>
                )}

                {/* Mobile-Friendly Rapor Kinerja Saya Hero Banner on /my-profile */}
                {props.isSelfRoute && live && (() => {
                    const numericScores = live.modules
                        .map((m) => (m.total_score ? Number(m.total_score) : null))
                        .filter((v): v is number => v !== null && Number.isFinite(v));
                    const headlineScore =
                        pr?.final_score ??
                        (numericScores.length > 0
                            ? (
                                  numericScores.reduce((a, b) => a + b, 0) / numericScores.length
                              ).toFixed(2)
                            : null);
                    const scoreNum = headlineScore ? Number(headlineScore) : null;
                    const gradeLabel =
                        scoreNum === null
                            ? 'Sedang Berjalan'
                            : scoreNum >= 90
                              ? 'Sangat Baik'
                              : scoreNum >= 80
                                ? 'Baik'
                                : scoreNum >= 70
                                  ? 'Cukup'
                                  : 'Perlu Pembinaan';
                    return (
                        <section className="rounded-2xl bg-gradient-to-br from-[#163C72] via-[#1E4D8C] to-[#2760AD] p-4 sm:p-5 text-white shadow-sm space-y-4">
                            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                                <div className="space-y-1 min-w-0">
                                    <p className="text-[11px] font-semibold uppercase tracking-wider text-blue-200">
                                        Rapor Kinerja Saya · {live.label}
                                    </p>
                                    <h1 className="text-lg sm:text-xl font-bold leading-snug truncate">
                                        {emp.full_name}
                                    </h1>
                                    <p className="text-xs text-blue-100">
                                        <span className="font-mono font-semibold">{emp.employee_code}</span> ·{' '}
                                        {emp.department_name} · {emp.position_name}
                                    </p>
                                </div>

                                <div className="flex items-center justify-between sm:justify-end gap-3 rounded-xl bg-white/12 px-4 py-2.5 backdrop-blur-xs">
                                    <div>
                                        <p className="text-[10px] uppercase tracking-wide text-blue-100">
                                            {pr?.final_score ? 'Skor Akhir Resmi' : 'Rata-Rata Live'}
                                        </p>
                                        <p className="text-2xl font-bold font-mono tabular-nums leading-tight">
                                            {headlineScore ?? '—'}
                                        </p>
                                    </div>
                                    <span className="rounded-full bg-white/20 px-2.5 py-1 text-[11px] font-semibold text-white">
                                        {gradeLabel}
                                    </span>
                                </div>
                            </div>

                            {/* Touch-friendly module progress bars */}
                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
                                {live.modules.map((m) => {
                                    const num = m.total_score ? Number(m.total_score) : 0;
                                    const pct = Math.min(100, Math.max(0, Number.isFinite(num) ? num : 0));
                                    return (
                                        <button
                                            key={m.key}
                                            type="button"
                                            onClick={() => {
                                                selectTab('performance');
                                                setExpandedModules((prev) => ({ ...prev, [m.key]: true }));
                                            }}
                                            className="text-left rounded-xl bg-white/10 hover:bg-white/16 transition px-3.5 py-2.5 space-y-1.5 cursor-pointer"
                                        >
                                            <div className="flex items-center justify-between gap-2 text-xs">
                                                <span className="font-semibold truncate">{m.label}</span>
                                                <span className="font-mono font-bold tabular-nums shrink-0">
                                                    {m.total_score ?? 'Menunggu'}
                                                </span>
                                            </div>
                                            <div className="h-1.5 w-full rounded-full bg-white/20 overflow-hidden">
                                                <div
                                                    className={`h-full rounded-full ${
                                                        m.is_complete ? 'bg-emerald-300' : 'bg-amber-300'
                                                    }`}
                                                    style={{ width: `${m.total_score ? pct : 0}%` }}
                                                />
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-2 pt-1 border-t border-white/15 text-xs">
                                <div className="flex items-center gap-2">
                                    <span className="text-blue-100 text-[11px]">Pilih Bulan:</span>
                                    <input
                                        type="month"
                                        value={live.month}
                                        onChange={(e) =>
                                            e.target.value &&
                                            reloadParams({ month: e.target.value, tab: 'performance' })
                                        }
                                        className="rounded-lg border border-white/25 bg-white/15 px-2.5 py-1 text-xs font-mono text-white"
                                    />
                                </div>
                                <a
                                    href={`/reports/employee-dossier/${emp.id}/pdf${
                                        props.selectedPeriodId ? `?period_id=${props.selectedPeriodId}` : ''
                                    }`}
                                    className="inline-flex items-center rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-[#1E4D8C] hover:bg-blue-50"
                                >
                                    Unduh Rapor PDF
                                </a>
                            </div>
                        </section>
                    );
                })()}

                {/* Header card + Quick Module Score Overview Strip (Admin/HRD View) */}
                {!props.isSelfRoute && (
                <section className="bg-white rounded-xl border border-slate-200 shadow-xs p-5 space-y-4">
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div className="space-y-1">
                            <div className="flex flex-wrap items-center gap-2.5">
                                <h1 className="text-xl font-bold text-slate-900">{emp.full_name}</h1>
                                <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-mono font-semibold text-slate-700">
                                    {emp.employee_code}
                                </span>
                                <span className="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700">
                                    {emp.employment_status_label}
                                </span>
                            </div>
                            <p className="text-xs text-slate-600">
                                {emp.department_name}
                                {emp.section_name ? ` / ${emp.section_name}` : ''} · {emp.position_name}{' '}
                                · {emp.work_location_name}
                            </p>
                            <p className="text-[11px] text-slate-500">
                                Masuk {emp.join_date} (Masa kerja {emp.tenure_label}) · Hubungan Kerja:{' '}
                                <strong className="text-slate-700">{emp.employment_type_label}</strong>{' '}
                                · Skema:{' '}
                                <strong className="text-[#1E4D8C]">{emp.duty_kind_label}</strong>
                            </p>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <a
                                href={`/reports/employee-dossier/${emp.id}/pdf${
                                    props.selectedPeriodId ? `?period_id=${props.selectedPeriodId}` : ''
                                }`}
                                className="rounded-lg bg-[#1E4D8C] text-white px-3.5 py-2 text-xs font-semibold hover:bg-[#173D70]"
                            >
                                Unduh Dossier PDF
                            </a>
                            {props.canManageContracts && (
                                <button
                                    type="button"
                                    onClick={() => setShowContractModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    + Kontrak Kerja
                                </button>
                            )}
                            {props.canManageDocuments && (
                                <button
                                    type="button"
                                    onClick={() => setShowDocModal(true)}
                                    className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    + Unggah Dokumen
                                </button>
                            )}
                            {props.canUpdate && (
                                <button
                                    type="button"
                                    onClick={() => setShowProvisionModal(true)}
                                    className="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs font-medium text-[#1E4D8C] hover:bg-blue-100 cursor-pointer"
                                >
                                    {props.hasUserAccount
                                        ? `Reset Password (${props.userAccountLogin ?? emp.employee_code})`
                                        : 'Buat Akun Login NIK'}
                                </button>
                            )}
                        </div>
                    </div>

                    {live && (
                        <div className="border-t border-slate-100 pt-3.5 space-y-2">
                            <div className="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                                <span className="font-semibold text-slate-600">
                                    Ringkasan {live.total_modules} Penilaian Aktif ·{' '}
                                    <span className="font-normal text-slate-500">{live.label}</span>
                                </span>
                                <button
                                    type="button"
                                    onClick={() => selectTab('performance')}
                                    className="font-semibold text-[#1E4D8C] hover:underline cursor-pointer"
                                >
                                    Lihat Rincian Semua Penilaian &rarr;
                                </button>
                            </div>
                            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-7 gap-2">
                                <button
                                    type="button"
                                    onClick={() => selectTab('performance')}
                                    className="text-left rounded-lg border border-blue-200 bg-[#EEF4FC]/70 px-3 py-2 hover:bg-[#EEF4FC] transition cursor-pointer"
                                >
                                    <p className="text-[10px] font-medium text-[#1E4D8C] uppercase tracking-wide">
                                        Komposit / Kumulatif
                                    </p>
                                    <p className="text-sm font-bold font-mono tabular-nums text-[#1E4D8C] mt-0.5">
                                        {pr?.final_score ??
                                            props.dossier.historical.cumulative_score ??
                                            '—'}
                                    </p>
                                </button>
                                {live.modules.map((m) => (
                                    <button
                                        key={m.key}
                                        type="button"
                                        onClick={() => selectTab('performance')}
                                        className="text-left rounded-lg border border-slate-200 bg-slate-50/80 px-3 py-2 hover:border-[#1E4D8C]/40 hover:bg-white transition cursor-pointer"
                                    >
                                        <div className="flex items-center justify-between gap-1">
                                            <p className="text-[10px] font-medium text-slate-500 truncate">
                                                {m.label}
                                            </p>
                                            <span
                                                className={`h-1.5 w-1.5 rounded-full shrink-0 ${
                                                    m.is_complete ? 'bg-emerald-500' : 'bg-amber-400'
                                                }`}
                                            />
                                        </div>
                                        <p className="text-sm font-bold font-mono tabular-nums text-slate-900 mt-0.5">
                                            {m.total_score ?? 'PENDING'}
                                        </p>
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
                </section>
                )}

                {/* Tab bar — Zero-refresh client-side switch */}
                <div className="flex items-center gap-1 border-b border-slate-200 overflow-x-auto">
                    {tabs.map((t) => (
                        <button
                            key={t.id}
                            type="button"
                            onClick={() => selectTab(t.id)}
                            className={`px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors whitespace-nowrap cursor-pointer ${
                                tab === t.id
                                    ? 'border-[#1E4D8C] text-[#1E4D8C]'
                                    : 'border-transparent text-slate-500 hover:text-slate-700'
                            }`}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>

                {/* Tab 1: Info & historical lookup */}
                {tab === 'info' && (
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <section className="bg-white rounded-xl border border-slate-200 p-5 space-y-3 text-xs">
                            <h2 className="text-sm font-semibold text-slate-900">Biodata & Kontrak</h2>
                            <dl className="grid grid-cols-2 gap-y-2.5 gap-x-4">
                                <div>
                                    <dt className="text-slate-500">NIK Karyawan</dt>
                                    <dd className="font-mono font-semibold">{emp.employee_code}</dd>
                                </div>
                                <div>
                                    <dt className="text-slate-500">Jenis Kelamin</dt>
                                    <dd className="font-medium">
                                        {emp.gender === 'P' ? 'Perempuan' : 'Laki-laki'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-slate-500">Email</dt>
                                    <dd className="font-medium">{emp.email ?? '—'}</dd>
                                </div>
                                <div>
                                    <dt className="text-slate-500">Telepon</dt>
                                    <dd className="font-medium">{emp.phone ?? '—'}</dd>
                                </div>
                                <div>
                                    <dt className="text-slate-500">Periode Kontrak Saat Ini</dt>
                                    <dd className="font-medium">
                                        {emp.contract_start ?? '—'} s/d{' '}
                                        {emp.contract_end ?? 'Tetap / Tidak Terbatas'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-slate-500">Duty Kind (Skema Lembur)</dt>
                                    <dd className="font-medium text-[#1E4D8C]">
                                        {emp.duty_kind_label}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-slate-500">Pendidikan Terakhir</dt>
                                    <dd className="font-medium">{emp.education_level ?? '—'}</dd>
                                </div>
                                <div>
                                    <dt className="text-slate-500">Atasan Langsung</dt>
                                    <dd className="font-medium">{emp.supervisor_label ?? '—'}</dd>
                                </div>
                            </dl>
                        </section>

                        <section className="bg-white rounded-xl border border-slate-200 p-5 space-y-3 text-xs">
                            <div className="flex items-center justify-between gap-2">
                                <h2 className="text-sm font-semibold text-slate-900">
                                    Penempatan Historis pada Tanggal
                                </h2>
                                <input
                                    type="date"
                                    value={lookupDate}
                                    onChange={(e) => {
                                        setLookupDate(e.target.value);
                                        reloadParams({ lookup_date: e.target.value, tab: 'info' });
                                    }}
                                    className="rounded border border-slate-300 px-2.5 py-1 text-xs"
                                />
                            </div>
                            {props.historicalAssignment ? (
                                <div className="rounded-lg bg-slate-50 border border-slate-200 p-3 space-y-1">
                                    <p className="font-semibold text-slate-900">
                                        {props.historicalAssignment.department_name}
                                        {props.historicalAssignment.section_name
                                            ? ` / ${props.historicalAssignment.section_name}`
                                            : ''}
                                    </p>
                                    <p className="text-slate-600">
                                        Jabatan: {props.historicalAssignment.position_name}
                                    </p>
                                    <p className="text-[11px] text-slate-500">
                                        Efektif {props.historicalAssignment.effective_date} (
                                        {props.historicalAssignment.movement_type})
                                    </p>
                                </div>
                            ) : (
                                <p className="text-slate-500">
                                    Menggunakan penempatan master: {emp.department_name} ·{' '}
                                    {emp.position_name}
                                </p>
                            )}
                        </section>
                    </div>
                )}

                {/* Tab 2: ALL Assessments & Performance History */}
                {tab === 'performance' && (
                    <div className="space-y-5">
                        {/* Filter & Cumulative Header Bar */}
                        <section className="bg-white rounded-xl border border-slate-200 p-4 flex flex-wrap items-center justify-between gap-4">
                            <div className="flex flex-wrap items-center gap-6">
                                <div className="text-xs space-y-0.5">
                                    <p className="text-slate-500">Skor Kumulatif Multi-Tahun</p>
                                    <p className="text-xl font-bold font-mono tabular-nums text-slate-900">
                                        {props.dossier.historical.cumulative_score ?? '—'}{' '}
                                        <span className="text-xs font-sans font-normal text-slate-500">
                                            ({props.dossier.historical.years_count} tahun ·{' '}
                                            {props.dossier.historical.weighting_scheme_label})
                                        </span>
                                    </p>
                                </div>
                                {pkwttRec && (
                                    <div className="border-l border-slate-200 pl-5 text-xs space-y-0.5">
                                        <p className="text-slate-500">
                                            Rekomendasi Karyawan Tetap (PKWTT) · {pkwttRec.period_code}
                                        </p>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span
                                                className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ring-1 ${
                                                    pkwttRec.eligibility_passed
                                                        ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
                                                        : 'bg-amber-50 text-amber-800 ring-amber-200'
                                                }`}
                                            >
                                                {pkwttRec.system_recommendation_label}
                                            </span>
                                            <span className="text-[11px] text-slate-600">
                                                Keputusan:{' '}
                                                <strong>{pkwttRec.management_decision_label}</strong>
                                                {pkwttRec.decree_number
                                                    ? ` (SK ${pkwttRec.decree_number})`
                                                    : ''}
                                            </span>
                                        </div>
                                    </div>
                                )}
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                                {props.periods.length > 0 && (
                                    <select
                                        value={props.selectedPeriodId ?? ''}
                                        onChange={(e) =>
                                            reloadParams({
                                                period_id: e.target.value
                                                    ? Number(e.target.value)
                                                    : null,
                                                month: null,
                                                tab: 'performance',
                                            })
                                        }
                                        className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                    >
                                        {props.periods.map((p) => (
                                            <option key={p.id} value={p.id}>
                                                Periode: {p.code} — {p.name}
                                            </option>
                                        ))}
                                    </select>
                                )}
                                <input
                                    type="month"
                                    value={live?.month ?? ''}
                                    onChange={(e) =>
                                        reloadParams({
                                            month: e.target.value || null,
                                            tab: 'performance',
                                        })
                                    }
                                    title="Filter evaluasi live per bulan"
                                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-mono"
                                />
                                <button
                                    type="button"
                                    onClick={toggleAllModules}
                                    className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    {showAllIndicators ? 'Ringkas Indikator' : 'Buka Semua Indikator'}
                                </button>
                            </div>
                        </section>

                        {/* Saved Composite Snapshot for Selected Period */}
                        <section className="bg-white rounded-xl border border-slate-200 p-5 text-xs">
                            <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                                <div>
                                    <h2 className="text-sm font-semibold text-slate-900">
                                        Skor Komposit Resmi Periode Terpilih
                                    </h2>
                                    <p className="text-[11px] text-slate-500">
                                        Hasil kalkulasi resmi dari Scoring Engine untuk periode penilaian yang dipilih.
                                    </p>
                                </div>
                                {pr && (
                                    <span
                                        className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ring-1 ${
                                            pr.completeness_status === 'complete'
                                                ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
                                                : 'bg-amber-50 text-amber-800 ring-amber-200'
                                        }`}
                                    >
                                        {pr.completeness_status.toUpperCase()}
                                    </span>
                                )}
                            </div>
                            {pr ? (
                                <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3">
                                    {[
                                        ['Final Score', pr.final_score ?? pr.completeness_status, true],
                                        ['HRD', pr.hrd ?? '—', false],
                                        ['Produksi', pr.production ?? '—', false],
                                        ['QC', pr.qc ?? '—', false],
                                        ['IE & Skill', pr.ie ?? '—', false],
                                        ['HSE', pr.hse ?? '—', false],
                                        ['5R', pr.five_s ?? '—', false],
                                    ].map(([lbl, val, isFinal]) => (
                                        <div
                                            key={String(lbl)}
                                            className={`rounded-lg border p-3 ${
                                                isFinal
                                                    ? 'border-blue-200 bg-[#EEF4FC]/70'
                                                    : 'border-slate-200 bg-slate-50'
                                            }`}
                                        >
                                            <p className="text-[11px] text-slate-500">{lbl}</p>
                                            <p
                                                className={`text-sm font-bold font-mono tabular-nums mt-0.5 ${
                                                    isFinal ? 'text-[#1E4D8C]' : 'text-slate-900'
                                                }`}
                                            >
                                                {val}
                                            </p>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-slate-500">
                                    Skor komposit resmi periode ini belum dikalkulasi di Scoring Engine.
                                    Di bawah ini ditampilkan evaluasi live seluruh {live?.total_modules ?? 6} modul penilaian aktif secara real-time.
                                </p>
                            )}
                        </section>

                        {/* All Live Module Assessments with Full Indicator Breakdown */}
                        {live && (
                            <section className="space-y-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <h2 className="text-sm font-semibold text-slate-900">
                                            Detail Lengkap {live.total_modules} Modul Penilaian (Live)
                                        </h2>
                                        <p className="text-[11px] text-slate-500">
                                            Rentang evaluasi: <strong>{live.label}</strong>
                                            {live.mode === 'month' && (
                                                <>
                                                    {' '}
                                                    (
                                                    <span className="font-mono">
                                                        {live.start_date} s/d {live.end_date}
                                                    </span>
                                                    )
                                                </>
                                            )}{' '}
                                            · {live.complete_modules} dari {live.total_modules} modul lengkap.
                                        </p>
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                                    {live.modules.map((mod) => {
                                        const expanded = isModuleExpanded(mod.key);
                                        return (
                                            <div
                                                key={mod.key}
                                                className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-hidden"
                                            >
                                                <div className="flex items-center justify-between gap-3 px-4 py-3 border-b border-slate-100 bg-slate-50/70">
                                                    <div className="min-w-0">
                                                        <div className="flex items-center gap-2">
                                                            <h3 className="text-xs font-bold text-slate-900 truncate">
                                                                {mod.label}
                                                            </h3>
                                                            <span
                                                                className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${
                                                                    mod.is_complete
                                                                        ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
                                                                        : 'bg-amber-50 text-amber-800 ring-amber-200'
                                                                }`}
                                                            >
                                                                {mod.is_complete
                                                                    ? 'COMPLETE'
                                                                    : mod.status}
                                                            </span>
                                                        </div>
                                                        {mod.profile_code && (
                                                            <p className="text-[10px] text-slate-500 font-mono mt-0.5">
                                                                Profil KPI: {mod.profile_code}
                                                            </p>
                                                        )}
                                                    </div>
                                                    <div className="flex items-center gap-3 shrink-0">
                                                        <span className="text-base font-bold font-mono tabular-nums text-[#1E4D8C]">
                                                            {mod.total_score ?? '—'}
                                                        </span>
                                                        <button
                                                            type="button"
                                                            onClick={() => toggleModule(mod.key)}
                                                            className="rounded border border-slate-300 bg-white px-2 py-0.5 text-[10px] font-medium text-slate-600 hover:bg-slate-50 cursor-pointer"
                                                        >
                                                            {expanded ? 'Tutup' : 'Rincian'}
                                                        </button>
                                                    </div>
                                                </div>

                                                {mod.missing_reasons.length > 0 && (
                                                    <div className="bg-amber-50/70 border-b border-amber-100 px-4 py-2 text-[11px] text-amber-900 space-y-0.5">
                                                        {mod.missing_reasons.map((r, idx) => (
                                                            <p key={idx}>• {r}</p>
                                                        ))}
                                                    </div>
                                                )}

                                                {expanded && (
                                                    <div className="divide-y divide-slate-100 text-xs">
                                                        {mod.indicators.length === 0 ? (
                                                            <p className="px-4 py-3 text-[11px] text-slate-400">
                                                                Tidak ada rincian indikator pada konfigurasi modul ini.
                                                            </p>
                                                        ) : (
                                                            mod.indicators.map((ind) => (
                                                                <div
                                                                    key={ind.code}
                                                                    className="px-4 py-2.5 space-y-0.5 hover:bg-slate-50/60"
                                                                >
                                                                    <div className="flex items-center justify-between gap-2">
                                                                        <div className="min-w-0">
                                                                            <span className="font-mono text-[10px] text-slate-400 mr-1.5">
                                                                                {ind.code}
                                                                            </span>
                                                                            <span className="font-semibold text-slate-800">
                                                                                {ind.name}
                                                                            </span>
                                                                        </div>
                                                                        <div className="flex items-center gap-2.5 shrink-0 font-mono tabular-nums text-[11px]">
                                                                            <span className="text-slate-400">
                                                                                {ind.weight_pct}%
                                                                            </span>
                                                                            <span className="font-bold text-slate-900">
                                                                                {ind.score ?? '—'}
                                                                            </span>
                                                                            {ind.weighted_score && (
                                                                                <span className="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-[#1E4D8C]">
                                                                                    +{ind.weighted_score}
                                                                                </span>
                                                                            )}
                                                                        </div>
                                                                    </div>
                                                                    {ind.detail && (
                                                                        <p className="text-[11px] text-slate-500">
                                                                            {ind.detail}
                                                                        </p>
                                                                    )}
                                                                </div>
                                                            ))
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </section>
                        )}

                        {/* Multi-Period Assessment Score History */}
                        {periodHistory.length > 0 && (
                            <section className="bg-white rounded-xl border border-slate-200 overflow-hidden">
                                <div className="px-4 py-3 border-b border-slate-200 bg-slate-50/70">
                                    <h2 className="text-xs font-bold uppercase tracking-wide text-slate-700">
                                        Riwayat Skor Komposit Antar Periode
                                    </h2>
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-4 py-2">Periode</th>
                                                <th className="px-3 py-2 text-right">HRD</th>
                                                <th className="px-3 py-2 text-right">Prod</th>
                                                <th className="px-3 py-2 text-right">QC</th>
                                                <th className="px-3 py-2 text-right">IE</th>
                                                <th className="px-3 py-2 text-right">HSE</th>
                                                <th className="px-3 py-2 text-right">5R</th>
                                                <th className="px-4 py-2 text-right">Final</th>
                                                <th className="px-4 py-2">Status</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100 font-mono tabular-nums">
                                            {periodHistory.map((h) => (
                                                <tr key={h.period_id} className="hover:bg-slate-50/70">
                                                    <td className="px-4 py-2 font-sans">
                                                        <span className="font-mono font-semibold text-slate-800">
                                                            {h.period_code}
                                                        </span>{' '}
                                                        <span className="text-slate-500">
                                                            · {h.period_name}
                                                        </span>
                                                    </td>
                                                    <td className="px-3 py-2 text-right">{h.hrd ?? '—'}</td>
                                                    <td className="px-3 py-2 text-right">
                                                        {h.production ?? '—'}
                                                    </td>
                                                    <td className="px-3 py-2 text-right">{h.qc ?? '—'}</td>
                                                    <td className="px-3 py-2 text-right">{h.ie ?? '—'}</td>
                                                    <td className="px-3 py-2 text-right">{h.hse ?? '—'}</td>
                                                    <td className="px-3 py-2 text-right">
                                                        {h.five_s ?? '—'}
                                                    </td>
                                                    <td className="px-4 py-2 text-right font-bold text-[#1E4D8C]">
                                                        {h.final_score ?? '—'}
                                                    </td>
                                                    <td className="px-4 py-2 font-sans">
                                                        <span
                                                            className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${
                                                                h.completeness_status === 'complete'
                                                                    ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
                                                                    : 'bg-amber-50 text-amber-800 ring-amber-200'
                                                            }`}
                                                        >
                                                            {h.completeness_status}
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                        )}

                        {/* 3 Supporting Assessment Panels: Skill Matrix, 3-Tier Training, Disciplinary SP */}
                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-4 text-xs">
                            {/* Skill Matrix */}
                            <section className="rounded-xl border border-slate-200 bg-white overflow-hidden">
                                <div className="px-4 py-3 border-b border-slate-200 bg-slate-50/70 flex items-center justify-between">
                                    <h3 className="font-bold text-slate-800">
                                        Skill Matrix Terverifikasi (IE)
                                    </h3>
                                    <span className="font-mono text-[11px] text-slate-500">
                                        {skills.length} skill
                                    </span>
                                </div>
                                <div className="divide-y divide-slate-100">
                                    {skills.length === 0 ? (
                                        <p className="px-4 py-6 text-center text-slate-400">
                                            Belum ada skill terverifikasi.
                                        </p>
                                    ) : (
                                        skills.map((sk) => (
                                            <div
                                                key={sk.id}
                                                className="px-4 py-2.5 flex items-center justify-between gap-2"
                                            >
                                                <div className="min-w-0">
                                                    <p className="font-semibold text-slate-800 truncate">
                                                        {sk.name}
                                                    </p>
                                                    <p className="text-[10px] text-slate-500 font-mono">
                                                        {sk.code} · {sk.skill_type}
                                                        {sk.last_assessed_at
                                                            ? ` · ${sk.last_assessed_at}`
                                                            : ''}
                                                    </p>
                                                </div>
                                                <div className="text-right shrink-0">
                                                    <span className="rounded bg-[#EEF4FC] px-2 py-0.5 font-mono text-[11px] font-bold text-[#1E4D8C]">
                                                        L{sk.current_level}
                                                    </span>
                                                    <p className="text-[10px] font-mono text-slate-500 mt-0.5">
                                                        {sk.current_score}
                                                    </p>
                                                </div>
                                            </div>
                                        ))
                                    )}
                                </div>
                            </section>

                            {/* Training History (3-Tier) */}
                            <section className="rounded-xl border border-slate-200 bg-white overflow-hidden">
                                <div className="px-4 py-3 border-b border-slate-200 bg-slate-50/70 flex items-center justify-between">
                                    <h3 className="font-bold text-slate-800">
                                        Riwayat Pelatihan (3-Tier)
                                    </h3>
                                    <span className="font-mono text-[11px] text-slate-500">
                                        {trainings.length} catatan
                                    </span>
                                </div>
                                <div className="divide-y divide-slate-100 max-h-72 overflow-y-auto">
                                    {trainings.length === 0 ? (
                                        <p className="px-4 py-6 text-center text-slate-400">
                                            Belum ada catatan pelatihan.
                                        </p>
                                    ) : (
                                        trainings.map((tr) => (
                                            <div key={tr.id} className="px-4 py-2.5 space-y-1">
                                                <div className="flex items-start justify-between gap-2">
                                                    <p className="font-semibold text-slate-800 leading-snug">
                                                        {tr.training_name}
                                                    </p>
                                                    <span
                                                        className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 shrink-0 ${tierBadgeClass(
                                                            tr.training_tier,
                                                        )}`}
                                                    >
                                                        {tr.training_tier_label}
                                                    </span>
                                                </div>
                                                <div className="flex flex-wrap items-center justify-between gap-1 text-[10px] text-slate-500">
                                                    <span>
                                                        {tr.scheduled_date} · {tr.completion_status_label}
                                                    </span>
                                                    {tr.score && (
                                                        <span className="font-mono font-semibold text-[#1E4D8C]">
                                                            Post-test: {tr.score}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                        ))
                                    )}
                                </div>
                            </section>

                            {/* Disciplinary / SP */}
                            <section className="rounded-xl border border-slate-200 bg-white overflow-hidden">
                                <div className="px-4 py-3 border-b border-slate-200 bg-slate-50/70 flex items-center justify-between">
                                    <h3 className="font-bold text-slate-800">
                                        Catatan Disiplin / SP
                                    </h3>
                                    <span className="font-mono text-[11px] text-slate-500">
                                        {disciplinary.length} catatan
                                    </span>
                                </div>
                                <div className="divide-y divide-slate-100">
                                    {disciplinary.length === 0 ? (
                                        <p className="px-4 py-6 text-center text-emerald-700 font-medium">
                                            Bersih — tidak ada catatan SP / pelanggaran.
                                        </p>
                                    ) : (
                                        disciplinary.map((sp) => (
                                            <div key={sp.id} className="px-4 py-2.5 space-y-0.5">
                                                <div className="flex items-center justify-between gap-2">
                                                    <span className="font-semibold text-slate-800">
                                                        {sp.letter_type_label}
                                                    </span>
                                                    <span
                                                        className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${
                                                            sp.status === 'active'
                                                                ? 'bg-red-50 text-red-700 ring-red-200'
                                                                : 'bg-slate-100 text-slate-600 ring-slate-200'
                                                        }`}
                                                    >
                                                        {sp.status}
                                                    </span>
                                                </div>
                                                <p className="text-[10px] text-slate-500 font-mono">
                                                    {sp.letter_number} · {sp.issued_date}
                                                    {sp.valid_until ? ` s/d ${sp.valid_until}` : ''}
                                                </p>
                                                <p className="text-[11px] text-slate-600">
                                                    {sp.violation_category}
                                                </p>
                                            </div>
                                        ))
                                    )}
                                </div>
                            </section>
                        </div>
                    </div>
                )}

                {/* Tab 3: Contracts */}
                {tab === 'contracts' && (
                    <section className="bg-white rounded-xl border border-slate-200 overflow-hidden">
                        <table className="w-full text-xs">
                            <thead className="bg-slate-50 text-slate-600 border-b border-slate-200">
                                <tr>
                                    <th className="px-4 py-2.5 text-left">Nomor Kontrak</th>
                                    <th className="px-4 py-2.5 text-left">Jenis</th>
                                    <th className="px-4 py-2.5 text-left">Berlaku</th>
                                    <th className="px-4 py-2.5 text-left">Status</th>
                                    <th className="px-4 py-2.5 text-right">Berkas</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {props.dossier.contracts.length === 0 && (
                                    <tr>
                                        <td colSpan={5} className="px-4 py-8 text-center text-slate-400">
                                            Belum ada riwayat kontrak kerja tercatat.
                                        </td>
                                    </tr>
                                )}
                                {props.dossier.contracts.map((c) => (
                                    <tr key={c.id}>
                                        <td className="px-4 py-2.5 font-mono font-semibold">
                                            {c.contract_number}
                                        </td>
                                        <td className="px-4 py-2.5">{c.contract_type_label}</td>
                                        <td className="px-4 py-2.5">
                                            {c.start_date} s/d {c.end_date ?? 'Tetap (PKWTT)'}
                                        </td>
                                        <td className="px-4 py-2.5">{c.status_label}</td>
                                        <td className="px-4 py-2.5 text-right">
                                            {c.has_file ? (
                                                <a
                                                    href={`/employees/${emp.id}/contracts/${c.id}/download`}
                                                    className="text-blue-700 hover:underline font-medium"
                                                >
                                                    Unduh Kontrak
                                                </a>
                                            ) : (
                                                <span className="text-slate-400">Tidak ada lampiran</span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </section>
                )}

                {/* Tab 4: Documents */}
                {tab === 'documents' && (
                    <section className="bg-white rounded-xl border border-slate-200 overflow-hidden">
                        <table className="w-full text-xs">
                            <thead className="bg-slate-50 text-slate-600 border-b border-slate-200">
                                <tr>
                                    <th className="px-4 py-2.5 text-left">Jenis</th>
                                    <th className="px-4 py-2.5 text-left">Judul & Nomor</th>
                                    <th className="px-4 py-2.5 text-left">Berkas</th>
                                    <th className="px-4 py-2.5 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {props.dossier.documents.length === 0 && (
                                    <tr>
                                        <td colSpan={4} className="px-4 py-8 text-center text-slate-400">
                                            Belum ada dokumen kepegawaian yang diunggah.
                                        </td>
                                    </tr>
                                )}
                                {props.dossier.documents.map((d) => (
                                    <tr key={d.id}>
                                        <td className="px-4 py-2.5 font-medium">
                                            {d.document_type_label}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <p className="font-semibold text-slate-900">{d.title}</p>
                                            {d.document_number && (
                                                <p className="text-[11px] font-mono text-slate-500">
                                                    No: {d.document_number}
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-4 py-2.5 text-slate-600">
                                            {d.original_filename}
                                        </td>
                                        <td className="px-4 py-2.5 text-right space-x-3">
                                            {d.has_file ? (
                                                <a
                                                    href={`/employees/${emp.id}/documents/${d.id}/download`}
                                                    className="text-blue-700 hover:underline font-medium"
                                                >
                                                    Unduh
                                                </a>
                                            ) : (
                                                <span className="inline-flex rounded bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700 ring-1 ring-emerald-600/20">
                                                    Terdata di Masterlist
                                                </span>
                                            )}
                                            {props.canManageDocuments && (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setDeletingDocId(d.id);
                                                        setDeleteReason('');
                                                    }}
                                                    className="text-red-600 hover:underline font-medium cursor-pointer"
                                                >
                                                    Hapus
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </section>
                )}

                {/* Tab 5: Movements */}
                {tab === 'movements' && (
                    <section className="bg-white rounded-xl border border-slate-200 overflow-hidden">
                        <table className="w-full text-xs">
                            <thead className="bg-slate-50 text-slate-600 border-b border-slate-200">
                                <tr>
                                    <th className="px-4 py-2.5 text-left">Efektif</th>
                                    <th className="px-4 py-2.5 text-left">Jenis</th>
                                    <th className="px-4 py-2.5 text-left">Perubahan Penempatan</th>
                                    <th className="px-4 py-2.5 text-left">Alasan / SK</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {props.dossier.movements.map((m) => (
                                    <tr key={m.id}>
                                        <td className="px-4 py-2.5 whitespace-nowrap">
                                            {m.effective_date}
                                            {m.end_date ? ` s/d ${m.end_date}` : ' (Aktif)'}
                                        </td>
                                        <td className="px-4 py-2.5 font-medium">{m.movement_type_label}</td>
                                        <td className="px-4 py-2.5">
                                            {m.from_department} ({m.from_position}) &rarr;{' '}
                                            <strong>{m.to_department}</strong> ({m.to_position})
                                        </td>
                                        <td className="px-4 py-2.5 text-slate-600">
                                            {m.decree_number ? `[SK ${m.decree_number}] ` : ''}
                                            {m.reason}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </section>
                )}

                {/* Contract modal */}
                <Modal
                    open={showContractModal}
                    onClose={() => setShowContractModal(false)}
                    preventClose={busy}
                    size="md"
                    title="Tambah Kontrak Kerja Baru"
                    subtitle={`Karyawan: ${emp.full_name} (${emp.employee_code})`}
                >
                    <form onSubmit={submitContract} className="space-y-3.5">
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Nomor Kontrak</label>
                                <input
                                    type="text"
                                    required
                                    value={cNumber}
                                    onChange={(e) => setCNumber(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Jenis Kontrak</label>
                                <select
                                    value={cType}
                                    onChange={(e) => setCType(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="probation">Masa Percobaan</option>
                                    <option value="pkwt_1">PKWT Tahap 1</option>
                                    <option value="pkwt_2">PKWT Tahap 2</option>
                                    <option value="pkwt_3">PKWT Tahap 3</option>
                                    <option value="pkwtt">PKWTT (Karyawan Tetap)</option>
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Tanggal Mulai</label>
                                <input
                                    type="date"
                                    required
                                    value={cStart}
                                    onChange={(e) => setCStart(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Tanggal Berakhir</label>
                                <input
                                    type="date"
                                    disabled={cType === 'pkwtt'}
                                    value={cEnd}
                                    onChange={(e) => setCEnd(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5 disabled:bg-slate-100"
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Status</label>
                                <select
                                    value={cStatus}
                                    onChange={(e) => setCStatus(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="active">Aktif</option>
                                    <option value="completed">Selesai (Arsip)</option>
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">
                                    Lampiran Kontrak (Opsional)
                                </label>
                                <input
                                    type="file"
                                    accept=".pdf,.jpg,.jpeg,.png"
                                    onChange={(e) => setCFile(e.target.files?.[0] ?? null)}
                                    className="w-full text-xs text-slate-600 file:mr-2.5 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-2.5 file:py-1.5 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                                />
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Catatan</label>
                            <input
                                type="text"
                                value={cNotes}
                                onChange={(e) => setCNotes(e.target.value)}
                                className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setShowContractModal(false)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={busy}
                                className="rounded-lg bg-[#1E4D8C] text-white px-4 py-1.5 text-xs font-semibold hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                            >
                                {busy ? 'Menyimpan...' : 'Simpan Kontrak'}
                            </button>
                        </div>
                    </form>
                </Modal>

                {/* Document Upload modal */}
                <Modal
                    open={showDocModal}
                    onClose={() => setShowDocModal(false)}
                    preventClose={busy}
                    size="md"
                    title="Unggah Dokumen Karyawan"
                    subtitle="Format yang didukung: PDF, JPG, PNG, WEBP (maks. 5 MB)."
                >
                    <form onSubmit={submitDocument} className="space-y-3.5">
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Jenis Dokumen</label>
                                <select
                                    value={dType}
                                    onChange={(e) => setDType(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="ktp">KTP</option>
                                    <option value="kk">Kartu Keluarga</option>
                                    <option value="ijazah">Ijazah</option>
                                    <option value="pkwt">Dokumen PKWT</option>
                                    <option value="sk_pengangkatan">SK Pengangkatan</option>
                                    <option value="sertifikat">Sertifikat</option>
                                    <option value="skck">SKCK</option>
                                    <option value="surat_kesehatan">Surat Sehat</option>
                                    <option value="lainnya">Lainnya</option>
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Nomor Dokumen</label>
                                <input
                                    type="text"
                                    value={dNum}
                                    onChange={(e) => setDNum(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Judul Dokumen</label>
                            <input
                                type="text"
                                required
                                value={dTitle}
                                onChange={(e) => setDTitle(e.target.value)}
                                className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                            />
                        </div>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Tanggal Terbit</label>
                                <input
                                    type="date"
                                    value={dIssued}
                                    onChange={(e) => setDIssued(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Masa Berlaku</label>
                                <input
                                    type="date"
                                    value={dExpiry}
                                    onChange={(e) => setDExpiry(e.target.value)}
                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Berkas Dokumen (PDF/JPG/PNG/WEBP max 5MB)
                            </label>
                            <input
                                type="file"
                                required
                                accept=".pdf,.jpg,.jpeg,.png,.webp"
                                onChange={(e) => setDFile(e.target.files?.[0] ?? null)}
                                className="w-full text-xs text-slate-600 file:mr-2.5 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-2.5 file:py-1.5 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Catatan</label>
                            <input
                                type="text"
                                value={dNotes}
                                onChange={(e) => setDNotes(e.target.value)}
                                className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setShowDocModal(false)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={busy}
                                className="rounded-lg bg-[#1E4D8C] text-white px-4 py-1.5 text-xs font-semibold hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                            >
                                {busy ? 'Mengunggah...' : 'Unggah'}
                            </button>
                        </div>
                    </form>
                </Modal>

                {/* Delete document modal */}
                <Modal
                    open={deletingDocId !== null}
                    onClose={() => setDeletingDocId(null)}
                    preventClose={busy}
                    size="sm"
                    tone="danger"
                    title="Konfirmasi Hapus Dokumen"
                    subtitle="Penghapusan dokumen bersifat permanen dan dicatat dalam jejak audit."
                >
                    <form onSubmit={submitDeleteDoc} className="space-y-4">
                        <div>
                            <label className="block font-medium mb-1">
                                Alasan Penghapusan (min. 5 karakter)
                            </label>
                            <textarea
                                rows={3}
                                required
                                minLength={5}
                                placeholder="Tuliskan alasan penghapusan dokumen untuk jejak audit..."
                                value={deleteReason}
                                onChange={(e) => setDeleteReason(e.target.value)}
                                className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setDeletingDocId(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={busy}
                                className="rounded-lg bg-red-600 text-white px-4 py-1.5 text-xs font-semibold hover:bg-red-700 disabled:opacity-50 cursor-pointer"
                            >
                                Hapus Permanen
                            </button>
                        </div>
                    </form>
                </Modal>

                {/* Provision login credentials modal */}
                <Modal
                    open={showProvisionModal}
                    onClose={() => setShowProvisionModal(false)}
                    preventClose={busy}
                    size="sm"
                    title={`Generate Akun & Kata Sandi (${emp.employee_code})`}
                    subtitle="Buat atau reset kredensial portal mandiri untuk karyawan ini."
                >
                    <form onSubmit={submitProvision} className="space-y-4">
                        <label className="flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={sendEmail}
                                onChange={(e) => setSendEmail(e.target.checked)}
                            />
                            <span>Catat pengiriman ke email ({emp.email ?? 'tidak tersedia'})</span>
                        </label>
                        {(props.errors?.email || props.errors?.employee_id) && (
                            <p className="text-xs text-red-600">
                                {props.errors.email ?? props.errors.employee_id}
                            </p>
                        )}
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setShowProvisionModal(false)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Tutup
                            </button>
                            <button
                                type="submit"
                                disabled={busy}
                                className="rounded-lg bg-[#1E4D8C] text-white px-4 py-1.5 text-xs font-semibold hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                            >
                                Generate Kata Sandi
                            </button>
                        </div>
                    </form>
                </Modal>
            </main>
        </div>
    );
}
