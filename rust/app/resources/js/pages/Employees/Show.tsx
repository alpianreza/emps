import { Head, Link, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

import AppHeader from '../../components/AppHeader';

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
    const props = usePage<PageProps>().props;
    const emp = props.employee;

    const [tab, setTab] = useState(props.activeTab);
    const [lookupDate, setLookupDate] = useState(props.lookupDate);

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

    function reloadParams(next: { tab?: string; lookup_date?: string; period_id?: number | null }) {
        router.get(
            baseRoute,
            {
                tab: next.tab ?? tab,
                lookup_date: next.lookup_date ?? lookupDate,
                period_id: next.period_id ?? props.selectedPeriodId ?? '',
            },
            { preserveState: true, replace: true },
        );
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
            { onFinish: () => setBusy(false) },
        );
    }

    const tabs = [
        { id: 'info' as const, label: 'Informasi & Penempatan' },
        { id: 'performance' as const, label: 'Performa & Histori' },
        { id: 'contracts' as const, label: `Kontrak (${props.dossier.contracts.length})` },
        { id: 'documents' as const, label: `Dokumen (${props.dossier.documents.length})` },
        { id: 'movements' as const, label: `Mutasi (${props.dossier.movements.length})` },
    ];

    const pr = props.dossier.periodResult;

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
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

                {props.flash?.toast && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">
                        {props.flash.toast}
                    </div>
                )}

                {props.flash?.provisionedCredentials && (
                    <div className="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-xs text-blue-900 space-y-1">
                        <p className="font-semibold">Kredensial Login Karyawan Baru / Ter-reset</p>
                        <p className="font-mono">
                            NIK Login: <strong>{props.flash.provisionedCredentials.nik_login}</strong>{' '}
                            | Kata Sandi Sementara:{' '}
                            <strong>{props.flash.provisionedCredentials.plain_password}</strong>
                        </p>
                    </div>
                )}

                {/* Header card */}
                <section className="bg-white rounded-xl border border-slate-200 shadow-xs p-5 flex flex-wrap items-start justify-between gap-4">
                    <div className="space-y-1">
                        <div className="flex items-center gap-2.5">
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
                            Masuk {emp.join_date} (Masa kerja {emp.tenure_label}) · Status:{' '}
                            <strong className="text-slate-700">{emp.employment_type_label}</strong>
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <a
                            href={`/reports/employee-dossier/${emp.id}/pdf${
                                props.selectedPeriodId ? `?period_id=${props.selectedPeriodId}` : ''
                            }`}
                            className="rounded-lg bg-slate-900 text-white px-3.5 py-2 text-xs font-medium hover:bg-slate-800"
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
                                className="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer"
                            >
                                {props.hasUserAccount
                                    ? `Reset Password (${props.userAccountLogin ?? emp.employee_code})`
                                    : 'Buat Akun Login NIK'}
                            </button>
                        )}
                    </div>
                </section>

                {/* Tab bar */}
                <div className="flex items-center gap-1 border-b border-slate-200 overflow-x-auto">
                    {tabs.map((t) => (
                        <button
                            key={t.id}
                            type="button"
                            onClick={() => setTab(t.id)}
                            className={`px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors whitespace-nowrap cursor-pointer ${
                                tab === t.id
                                    ? 'border-slate-900 text-slate-900'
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

                {/* Tab 2: Performance & Historical */}
                {tab === 'performance' && (
                    <div className="space-y-4">
                        <div className="flex items-center justify-between bg-white rounded-xl border border-slate-200 p-4">
                            <div className="text-xs space-y-0.5">
                                <p className="text-slate-500">Skor Kumulatif Multi-Tahun</p>
                                <p className="text-xl font-bold text-slate-900">
                                    {props.dossier.historical.cumulative_score ?? '—'}{' '}
                                    <span className="text-xs font-normal text-slate-500">
                                        ({props.dossier.historical.years_count} tahun ·{' '}
                                        {props.dossier.historical.weighting_scheme_label})
                                    </span>
                                </p>
                            </div>
                            <select
                                value={props.selectedPeriodId ?? ''}
                                onChange={(e) =>
                                    reloadParams({
                                        period_id: e.target.value ? Number(e.target.value) : null,
                                        tab: 'performance',
                                    })
                                }
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                            >
                                {props.periods.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.code} — {p.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <section className="bg-white rounded-xl border border-slate-200 p-5 text-xs">
                            <h2 className="text-sm font-semibold text-slate-900 mb-3">
                                Rincian Skor Periode Terpilih
                            </h2>
                            {pr ? (
                                <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3">
                                    {[
                                        ['Final Score', pr.final_score ?? pr.completeness_status],
                                        ['HRD', pr.hrd ?? '—'],
                                        ['Produksi', pr.production ?? '—'],
                                        ['QC', pr.qc ?? '—'],
                                        ['IE & Skill', pr.ie ?? '—'],
                                        ['HSE', pr.hse ?? '—'],
                                        ['5R', pr.five_s ?? '—'],
                                    ].map(([lbl, val]) => (
                                        <div
                                            key={lbl}
                                            className="rounded-lg border border-slate-200 bg-slate-50 p-3"
                                        >
                                            <p className="text-[11px] text-slate-500">{lbl}</p>
                                            <p className="text-sm font-bold text-slate-900 mt-0.5">
                                                {val}
                                            </p>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-slate-400">
                                    Belum ada hasil kalkulasi skor untuk periode ini.
                                </p>
                            )}
                        </section>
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
                                            <a
                                                href={`/employees/${emp.id}/documents/${d.id}/download`}
                                                className="text-blue-700 hover:underline font-medium"
                                            >
                                                Unduh
                                            </a>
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
                {showContractModal && (
                    <div className="fixed inset-0 z-50 bg-slate-900/40 flex items-center justify-center p-4">
                        <form
                            onSubmit={submitContract}
                            className="bg-white rounded-xl border border-slate-200 max-w-lg w-full p-5 space-y-3 text-xs shadow-lg"
                        >
                            <h2 className="text-sm font-semibold text-slate-900">
                                Tambah Kontrak Kerja Baru
                            </h2>
                            <div className="grid grid-cols-2 gap-3">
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
                            <div className="grid grid-cols-2 gap-3">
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
                                        className="w-full text-[11px]"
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
                            <div className="flex justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    onClick={() => setShowContractModal(false)}
                                    className="rounded border border-slate-300 px-3 py-1.5 font-medium cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={busy}
                                    className="rounded bg-slate-900 text-white px-4 py-1.5 font-medium cursor-pointer"
                                >
                                    Simpan Kontrak
                                </button>
                            </div>
                        </form>
                    </div>
                )}

                {/* Document Upload modal */}
                {showDocModal && (
                    <div className="fixed inset-0 z-50 bg-slate-900/40 flex items-center justify-center p-4">
                        <form
                            onSubmit={submitDocument}
                            className="bg-white rounded-xl border border-slate-200 max-w-lg w-full p-5 space-y-3 text-xs shadow-lg"
                        >
                            <h2 className="text-sm font-semibold text-slate-900">
                                Unggah Dokumen Karyawan
                            </h2>
                            <div className="grid grid-cols-2 gap-3">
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
                            <div className="grid grid-cols-2 gap-3">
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
                                    className="w-full text-[11px]"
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
                            <div className="flex justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    onClick={() => setShowDocModal(false)}
                                    className="rounded border border-slate-300 px-3 py-1.5 font-medium cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={busy}
                                    className="rounded bg-slate-900 text-white px-4 py-1.5 font-medium cursor-pointer"
                                >
                                    Unggah
                                </button>
                            </div>
                        </form>
                    </div>
                )}

                {/* Delete document modal */}
                {deletingDocId !== null && (
                    <div className="fixed inset-0 z-50 bg-slate-900/40 flex items-center justify-center p-4">
                        <form
                            onSubmit={submitDeleteDoc}
                            className="bg-white rounded-xl border border-slate-200 max-w-md w-full p-5 space-y-3 text-xs shadow-lg"
                        >
                            <h2 className="text-sm font-semibold text-red-700">
                                Konfirmasi Hapus Dokumen
                            </h2>
                            <textarea
                                rows={3}
                                required
                                minLength={5}
                                placeholder="Tuliskan alasan penghapusan dokumen untuk jejak audit..."
                                value={deleteReason}
                                onChange={(e) => setDeleteReason(e.target.value)}
                                className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                            />
                            <div className="flex justify-end gap-2">
                                <button
                                    type="button"
                                    onClick={() => setDeletingDocId(null)}
                                    className="rounded border border-slate-300 px-3 py-1.5 cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={busy}
                                    className="rounded bg-red-600 text-white px-4 py-1.5 font-medium cursor-pointer"
                                >
                                    Hapus Permanen
                                </button>
                            </div>
                        </form>
                    </div>
                )}

                {/* Provision login credentials modal */}
                {showProvisionModal && (
                    <div className="fixed inset-0 z-50 bg-slate-900/40 flex items-center justify-center p-4">
                        <form
                            onSubmit={submitProvision}
                            className="bg-white rounded-xl border border-slate-200 max-w-md w-full p-5 space-y-4 text-xs shadow-lg"
                        >
                            <h2 className="text-sm font-semibold text-slate-900">
                                Generate Akun & Kata Sandi Login ({emp.employee_code})
                            </h2>
                            <label className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={sendEmail}
                                    onChange={(e) => setSendEmail(e.target.checked)}
                                />
                                <span>Catat pengiriman ke email ({emp.email ?? 'tidak tersedia'})</span>
                            </label>
                            <div className="flex justify-end gap-2">
                                <button
                                    type="button"
                                    onClick={() => setShowProvisionModal(false)}
                                    className="rounded border border-slate-300 px-3 py-1.5 cursor-pointer"
                                >
                                    Tutup
                                </button>
                                <button
                                    type="submit"
                                    disabled={busy}
                                    className="rounded bg-blue-600 text-white px-4 py-1.5 font-medium cursor-pointer"
                                >
                                    Generate Kata Sandi
                                </button>
                            </div>
                        </form>
                    </div>
                )}
            </main>
        </div>
    );
}
