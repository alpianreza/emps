import { Head, router, usePage } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { FormEvent, useState } from 'react';
import AppHeader, { type SharedUser } from '../../components/AppHeader';
import InfoTooltip from '../../components/InfoTooltip';
import Modal from '../../components/Modal';
import { useLiveSearch } from '../../lib/useLiveSearch';

interface SystemSettingsValues {
    company_name: string;
    company_code: string;
    company_email_domain: string;
    historical_weight_latest_12m: number;
    historical_weight_prev_12m: number;
    historical_weight_earlier: number;
    min_tenure_months_for_kartap: number;
    contract_expiry_warning_days: number;
    require_complete_data_for_kartap: boolean;
    enable_smv_module: boolean;
}

interface UserAccessRow {
    id: number;
    name: string;
    email: string | null;
    username: string | null;
    role: string;
    is_active: boolean;
    last_login_at: string | null;
}

interface PeriodRow {
    id: number;
    code: string;
    name: string;
    period_type: string;
    start_date: string;
    end_date: string;
    status: string;
    results_count: number;
    locked_at: string | null;
    lock_reason: string | null;
    reopened_at: string | null;
    reopen_reason: string | null;
}

interface PageProps {
    auth?: { user?: SharedUser };
    activeTab: 'settings' | 'users' | 'periods';
    userSearch: string;
    capabilities: {
        canSettings: boolean;
        canUsers: boolean;
        canPeriodsManage: boolean;
        canPeriodsLock: boolean;
        canPeriodsUnlock: boolean;
    };
    settings: SystemSettingsValues;
    users: UserAccessRow[];
    roles: string[];
    periods: PeriodRow[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

export default function GovernanceSettings({
    activeTab,
    userSearch,
    capabilities,
    settings,
    users,
    roles,
    periods,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;

    const [form, setForm] = useState({
        ...settings,
        settings_reason: '',
    });
    const [searchUser, setSearchUser] = useState(userSearch);

    useLiveSearch(searchUser, userSearch, (next) => {
        if (activeTab !== 'users') return;
        router.get(
            '/settings',
            { tab: 'users', ...(next.trim() ? { user_search: next.trim() } : {}) },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    });

    const [editingUser, setEditingUser] = useState<UserAccessRow | null>(null);
    const [userForm, setUserForm] = useState({
        role_name: '',
        is_active: true,
        reason: '',
    });

    const [newPeriod, setNewPeriod] = useState({
        code: '',
        name: '',
        period_type: 'monthly',
        start_date: '',
        end_date: '',
    });

    const [lockAction, setLockAction] = useState<{ mode: 'lock' | 'unlock'; period: PeriodRow } | null>(
        null,
    );
    const [lockReason, setLockReason] = useState('');
    const [editingPeriod, setEditingPeriod] = useState<PeriodRow | null>(null);
    const [editPeriodForm, setEditPeriodForm] = useState({
        name: '',
        period_type: 'monthly',
        start_date: '',
        end_date: '',
    });

    const histSum =
        Number(form.historical_weight_latest_12m) +
        Number(form.historical_weight_prev_12m) +
        Number(form.historical_weight_earlier);

    function switchTab(tab: 'settings' | 'users' | 'periods') {
        router.get('/settings', { tab }, { preserveState: true, preserveScroll: true });
    }

    function handleSaveSettings(e: FormEvent) {
        e.preventDefault();
        router.post('/settings', form, {
            preserveScroll: true,
            onSuccess: () => setForm((prev) => ({ ...prev, settings_reason: '' })),
        });
    }

    function handleSaveUser(e: FormEvent) {
        e.preventDefault();
        if (!editingUser) return;
        router.post(`/settings/users/${editingUser.id}`, userForm, {
            preserveScroll: true,
            onSuccess: () => setEditingUser(null),
        });
    }

    function handleCreatePeriod(e: FormEvent) {
        e.preventDefault();
        router.post('/periods', newPeriod, {
            preserveScroll: true,
            onSuccess: () =>
                setNewPeriod({ code: '', name: '', period_type: 'monthly', start_date: '', end_date: '' }),
        });
    }

    function openEditPeriod(p: PeriodRow) {
        setEditingPeriod(p);
        setEditPeriodForm({
            name: p.name,
            period_type: p.period_type,
            start_date: p.start_date,
            end_date: p.end_date,
        });
    }

    function handleUpdatePeriod(e: FormEvent) {
        e.preventDefault();
        if (!editingPeriod) return;
        router.post(`/periods/${editingPeriod.id}/update`, editPeriodForm, {
            preserveScroll: true,
            onSuccess: () => setEditingPeriod(null),
        });
    }

    function handleDeletePeriod(p: PeriodRow) {
        if (!window.confirm(`Hapus periode kosong ${p.code} (${p.name})?`)) return;
        router.post(`/periods/${p.id}/delete`, {}, { preserveScroll: true });
    }

    function handleLockSubmit(e: FormEvent) {
        e.preventDefault();
        if (!lockAction) return;
        router.post(
            `/periods/${lockAction.period.id}/${lockAction.mode}`,
            { reason: lockReason },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setLockAction(null);
                    setLockReason('');
                },
            },
        );
    }

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Pengaturan Sistem, RBAC & Periode — EPMS" />
            <AppHeader active={activeTab === 'periods' ? 'periods' : 'settings'} />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-bold text-slate-900">
                            Pengaturan Sistem, Hak Akses &amp; Periode
                        </h1>
                        <InfoTooltip text="Pengaturan perusahaan, syarat pengangkatan karyawan tetap (PKWTT), manajemen hak akses pengguna, dan penguncian periode penilaian." />
                    </div>
                    <div className="flex items-center gap-1 rounded-xl border border-slate-200 bg-white p-1">
                        {capabilities.canSettings && (
                            <button
                                type="button"
                                onClick={() => switchTab('settings')}
                                className={`rounded-lg px-3 py-1.5 text-xs font-medium cursor-pointer ${
                                    activeTab === 'settings'
                                        ? 'bg-indigo-600 text-white'
                                        : 'text-slate-600 hover:bg-slate-100'
                                }`}
                            >
                                Pengaturan Sistem
                            </button>
                        )}
                        {capabilities.canUsers && (
                            <button
                                type="button"
                                onClick={() => switchTab('users')}
                                className={`rounded-lg px-3 py-1.5 text-xs font-medium cursor-pointer ${
                                    activeTab === 'users'
                                        ? 'bg-indigo-600 text-white'
                                        : 'text-slate-600 hover:bg-slate-100'
                                }`}
                            >
                                Pengguna & RBAC
                            </button>
                        )}
                        {(capabilities.canPeriodsManage ||
                            capabilities.canPeriodsLock ||
                            capabilities.canPeriodsUnlock) && (
                            <button
                                type="button"
                                onClick={() => switchTab('periods')}
                                className={`rounded-lg px-3 py-1.5 text-xs font-medium cursor-pointer ${
                                    activeTab === 'periods'
                                        ? 'bg-indigo-600 text-white'
                                        : 'text-slate-600 hover:bg-slate-100'
                                }`}
                            >
                                Periode Penilaian
                            </button>
                        )}
                    </div>
                </div>

                {toast && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800">
                        {toast}
                    </div>
                )}
                {Object.keys(errors).length > 0 && (
                    <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700">
                        <p className="font-semibold">Terdapat kesalahan:</p>
                        <ul className="mt-1 list-disc pl-5">
                            {Object.entries(errors).map(([k, v]) => (
                                <li key={k}>
                                    <span className="font-mono text-[11px]">{k}</span>: {v}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {/* TAB 1: SYSTEM SETTINGS */}
                {activeTab === 'settings' && capabilities.canSettings && (
                    <form onSubmit={handleSaveSettings} className="space-y-6">
                        <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                            <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs space-y-3 text-xs">
                                <h2 className="text-sm font-bold text-slate-900">Identitas Perusahaan & PKWTT</h2>
                                <div>
                                    <label className="block font-medium mb-1">Nama Perusahaan</label>
                                    <input
                                        type="text"
                                        required
                                        value={form.company_name}
                                        onChange={(e) => setForm({ ...form, company_name: e.target.value })}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                    />
                                </div>
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label className="block font-medium mb-1">Kode Perusahaan</label>
                                        <input
                                            type="text"
                                            required
                                            value={form.company_code}
                                            onChange={(e) => setForm({ ...form, company_code: e.target.value })}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium mb-1">Domain Email</label>
                                        <input
                                            type="text"
                                            required
                                            value={form.company_email_domain}
                                            onChange={(e) =>
                                                setForm({ ...form, company_email_domain: e.target.value })
                                            }
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                        />
                                    </div>
                                </div>
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label className="block font-medium mb-1">
                                            Masa Kerja Min. Karyawan Tetap (PKWTT) (Bln)
                                        </label>
                                        <input
                                            type="number"
                                            min={1}
                                            max={120}
                                            value={form.min_tenure_months_for_kartap}
                                            onChange={(e) =>
                                                setForm({
                                                    ...form,
                                                    min_tenure_months_for_kartap: Number(e.target.value),
                                                })
                                            }
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium mb-1">
                                            Peringatan Kontrak Berakhir (Hari)
                                        </label>
                                        <input
                                            type="number"
                                            min={7}
                                            max={180}
                                            value={form.contract_expiry_warning_days}
                                            onChange={(e) =>
                                                setForm({
                                                    ...form,
                                                    contract_expiry_warning_days: Number(e.target.value),
                                                })
                                            }
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                        />
                                    </div>
                                </div>
                                <label className="flex items-center gap-2 pt-1">
                                    <input
                                        type="checkbox"
                                        checked={form.require_complete_data_for_kartap}
                                        onChange={(e) =>
                                            setForm({ ...form, require_complete_data_for_kartap: e.target.checked })
                                        }
                                    />
                                    Wajibkan kelengkapan data untuk pengangkatan Karyawan Tetap (PKWTT)
                                </label>
                            </div>

                            <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs space-y-3 text-xs">
                                <div className="flex items-center justify-between">
                                    <h2 className="text-sm font-bold text-slate-900">
                                        Bobot Historis & Fitur Operasional
                                    </h2>
                                    <span
                                        className={`rounded-full px-2.5 py-0.5 font-bold ${
                                            histSum === 100
                                                ? 'bg-emerald-50 text-emerald-700'
                                                : 'bg-red-50 text-red-700'
                                        }`}
                                    >
                                        Total Bobot Historis: {histSum}%
                                    </span>
                                </div>
                                <div className="grid grid-cols-3 gap-3">
                                    <div>
                                        <label className="block font-medium mb-1">12 Bulan Terakhir (%)</label>
                                        <input
                                            type="number"
                                            min={10}
                                            max={100}
                                            value={form.historical_weight_latest_12m}
                                            onChange={(e) =>
                                                setForm({
                                                    ...form,
                                                    historical_weight_latest_12m: Number(e.target.value),
                                                })
                                            }
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium mb-1">13–24 Bulan (%)</label>
                                        <input
                                            type="number"
                                            min={0}
                                            max={90}
                                            value={form.historical_weight_prev_12m}
                                            onChange={(e) =>
                                                setForm({
                                                    ...form,
                                                    historical_weight_prev_12m: Number(e.target.value),
                                                })
                                            }
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium mb-1">&gt; 24 Bulan (%)</label>
                                        <input
                                            type="number"
                                            min={0}
                                            max={90}
                                            value={form.historical_weight_earlier}
                                            onChange={(e) =>
                                                setForm({
                                                    ...form,
                                                    historical_weight_earlier: Number(e.target.value),
                                                })
                                            }
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                        />
                                    </div>
                                </div>

                                <div className="rounded-lg border border-indigo-200 bg-indigo-50/50 p-3 space-y-1">
                                    <label className="flex items-center gap-2 font-semibold text-indigo-900">
                                        <input
                                            type="checkbox"
                                            checked={form.enable_smv_module}
                                            onChange={(e) =>
                                                setForm({ ...form, enable_smv_module: e.target.checked })
                                            }
                                        />
                                        Aktifkan Modul SMV & IE Standard
                                    </label>
                                    <p className="text-[11px] text-indigo-700 pl-5">
                                        Jika diubah, sistem otomatis menyinkronkan profil KPI standar antara mode
                                        Non-SMV (Basis Line Produksi) dan SMV. Perubahan bersifat reversibel.
                                    </p>
                                </div>

                                <div>
                                    <label className="block font-medium mb-1">
                                        Alasan Perubahan Pengaturan (min 5 karakter)
                                    </label>
                                    <input
                                        type="text"
                                        required
                                        minLength={5}
                                        value={form.settings_reason}
                                        onChange={(e) => setForm({ ...form, settings_reason: e.target.value })}
                                        placeholder="Wajib dicatat ke Audit Log..."
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                    />
                                </div>
                                <div className="flex justify-end">
                                    <button
                                        type="submit"
                                        className="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                                    >
                                        Simpan Pengaturan Sistem
                                    </button>
                                </div>
                            </div>
                        </div>
                    </form>
                )}

                {/* TAB 2: USERS & RBAC */}
                {activeTab === 'users' && capabilities.canUsers && (
                    <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <h2 className="text-sm font-bold text-slate-900">
                                Manajemen Akun & Role RBAC ({users.length} ditampilkan)
                            </h2>
                            <div className="relative flex items-center">
                                <Search
                                    className="pointer-events-none absolute left-2.5 h-3.5 w-3.5 text-slate-400"
                                    aria-hidden="true"
                                />
                                <input
                                    type="text"
                                    value={searchUser}
                                    onChange={(e) => setSearchUser(e.target.value)}
                                    placeholder="Cari nama, email, username..."
                                    className="rounded-lg border border-slate-300 bg-white pl-8 pr-7 py-1.5 text-xs w-60 focus:border-[#1E4D8C] focus:outline-none focus:ring-1 focus:ring-[#1E4D8C]"
                                />
                                {searchUser && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setSearchUser('');
                                            router.get(
                                                '/settings',
                                                { tab: 'users' },
                                                {
                                                    preserveState: true,
                                                    preserveScroll: true,
                                                    replace: true,
                                                },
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
                                <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-3 py-2">Pengguna</th>
                                        <th className="px-3 py-2">Username / Email</th>
                                        <th className="px-3 py-2">Role RBAC</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {users.map((u) => (
                                        <tr key={u.id}>
                                            <td className="px-3 py-2.5 font-semibold text-slate-900">{u.name}</td>
                                            <td className="px-3 py-2.5 text-slate-600">
                                                <span className="font-mono">{u.username ?? '-'}</span> · {u.email ?? '-'}
                                            </td>
                                            <td className="px-3 py-2.5">
                                                <span className="rounded bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700">
                                                    {u.role}
                                                </span>
                                            </td>
                                            <td className="px-3 py-2.5">
                                                <span
                                                    className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${
                                                        u.is_active
                                                            ? 'bg-emerald-50 text-emerald-700'
                                                            : 'bg-red-50 text-red-700'
                                                    }`}
                                                >
                                                    {u.is_active ? 'Aktif' : 'Nonaktif'}
                                                </span>
                                            </td>
                                            <td className="px-3 py-2.5 text-right">
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setEditingUser(u);
                                                        setUserForm({
                                                            role_name: u.role === '-' ? 'Employee' : u.role,
                                                            is_active: u.is_active,
                                                            reason: '',
                                                        });
                                                    }}
                                                    className="rounded border border-slate-300 px-2.5 py-1 text-[11px] hover:bg-slate-50 cursor-pointer"
                                                >
                                                    Atur Akses
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {/* TAB 3: PERFORMANCE PERIODS */}
                {activeTab === 'periods' && (
                    <div className="space-y-6">
                        {capabilities.canPeriodsManage && (
                            <form
                                onSubmit={handleCreatePeriod}
                                className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs space-y-3 text-xs"
                            >
                                <h2 className="text-sm font-bold text-slate-900">Buat Periode Penilaian Baru</h2>
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-6 items-end">
                                    <div>
                                        <label className="block font-medium mb-1">Kode Periode</label>
                                        <input
                                            type="text"
                                            required
                                            placeholder="PER-2026-12"
                                            value={newPeriod.code}
                                            onChange={(e) => setNewPeriod({ ...newPeriod, code: e.target.value })}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                        />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <label className="block font-medium mb-1">Nama Periode</label>
                                        <input
                                            type="text"
                                            required
                                            placeholder="Desember 2026"
                                            value={newPeriod.name}
                                            onChange={(e) => setNewPeriod({ ...newPeriod, name: e.target.value })}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium mb-1">Tipe</label>
                                        <select
                                            value={newPeriod.period_type}
                                            onChange={(e) =>
                                                setNewPeriod({ ...newPeriod, period_type: e.target.value })
                                            }
                                            className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                        >
                                            <option value="monthly">Bulanan</option>
                                            <option value="quarterly">Kuartalan</option>
                                            <option value="annual">Tahunan</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label className="block font-medium mb-1">Mulai</label>
                                        <input
                                            type="date"
                                            required
                                            value={newPeriod.start_date}
                                            onChange={(e) =>
                                                setNewPeriod({ ...newPeriod, start_date: e.target.value })
                                            }
                                            className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium mb-1">Selesai</label>
                                        <input
                                            type="date"
                                            required
                                            value={newPeriod.end_date}
                                            onChange={(e) => setNewPeriod({ ...newPeriod, end_date: e.target.value })}
                                            className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                        />
                                    </div>
                                </div>
                                <div className="flex justify-end">
                                    <button
                                        type="submit"
                                        className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                                    >
                                        Tambah Periode
                                    </button>
                                </div>
                            </form>
                        )}

                        <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-3 py-2">Kode & Nama</th>
                                        <th className="px-3 py-2">Rentang Tanggal</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2">Hasil Skor</th>
                                        <th className="px-3 py-2">Catatan Kunci / Buka</th>
                                        <th className="px-3 py-2 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {periods.map((p) => (
                                        <tr key={p.id}>
                                            <td className="px-3 py-2.5">
                                                <p className="font-mono font-bold text-indigo-700">{p.code}</p>
                                                <p className="font-semibold text-slate-900">{p.name}</p>
                                            </td>
                                            <td className="px-3 py-2.5 font-mono text-[11px]">
                                                {p.start_date} s/d {p.end_date}
                                            </td>
                                            <td className="px-3 py-2.5">
                                                <span
                                                    className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${
                                                        p.status === 'locked'
                                                            ? 'bg-red-50 text-red-700'
                                                            : 'bg-emerald-50 text-emerald-700'
                                                    }`}
                                                >
                                                    {p.status === 'locked' ? 'Terkunci (Locked)' : 'Terbuka (Open)'}
                                                </span>
                                            </td>
                                            <td className="px-3 py-2.5 font-mono">{p.results_count}</td>
                                            <td className="px-3 py-2.5 text-[11px] text-slate-600 max-w-xs">
                                                {p.status === 'locked'
                                                    ? p.lock_reason ?? '-'
                                                    : p.reopen_reason ?? '-'}
                                            </td>
                                            <td className="px-3 py-2.5 text-right whitespace-nowrap space-x-1.5">
                                                {p.status !== 'locked' && capabilities.canPeriodsManage && (
                                                    <button
                                                        type="button"
                                                        onClick={() => openEditPeriod(p)}
                                                        className="rounded border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                                    >
                                                        Ubah
                                                    </button>
                                                )}
                                                {p.status !== 'locked' &&
                                                    p.results_count === 0 &&
                                                    capabilities.canPeriodsManage && (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleDeletePeriod(p)}
                                                            className="rounded border border-red-200 bg-red-50 px-2.5 py-1 text-[11px] font-medium text-red-700 hover:bg-red-100 cursor-pointer"
                                                        >
                                                            Hapus
                                                        </button>
                                                    )}
                                                {p.status !== 'locked' && capabilities.canPeriodsLock && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setLockAction({ mode: 'lock', period: p });
                                                            setLockReason('');
                                                        }}
                                                        className="rounded bg-red-600 px-3 py-1 text-[11px] font-semibold text-white hover:bg-red-700 cursor-pointer"
                                                    >
                                                        Kunci Periode
                                                    </button>
                                                )}
                                                {p.status === 'locked' && capabilities.canPeriodsUnlock && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setLockAction({ mode: 'unlock', period: p });
                                                            setLockReason('');
                                                        }}
                                                        className="rounded border border-amber-400 bg-amber-50 px-3 py-1 text-[11px] font-semibold text-amber-800 hover:bg-amber-100 cursor-pointer"
                                                    >
                                                        Buka Kunci
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </main>

            {/* User Access Modal */}
            <Modal
                open={editingUser !== null}
                onClose={() => setEditingUser(null)}
                size="sm"
                title={editingUser ? `Ubah Akses: ${editingUser.name}` : ''}
                subtitle="Perubahan hak akses RBAC dicatat otomatis ke jejak audit."
            >
                {editingUser && (
                    <form onSubmit={handleSaveUser} className="space-y-4">
                        <div>
                            <label className="block font-medium mb-1">Role RBAC</label>
                            <select
                                value={userForm.role_name}
                                onChange={(e) => setUserForm({ ...userForm, role_name: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            >
                                {roles.map((r) => (
                                    <option key={r} value={r}>
                                        {r}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <label className="flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={userForm.is_active}
                                onChange={(e) => setUserForm({ ...userForm, is_active: e.target.checked })}
                            />
                            Akun Aktif (dapat login)
                        </label>
                        <div>
                            <label className="block font-medium mb-1">Alasan (min 5 karakter)</label>
                            <input
                                type="text"
                                required
                                minLength={5}
                                value={userForm.reason}
                                onChange={(e) => setUserForm({ ...userForm, reason: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        {(errors.role_name || errors.is_active || errors.reason) && (
                            <p className="text-xs text-red-600">
                                {errors.role_name ?? errors.is_active ?? errors.reason}
                            </p>
                        )}
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setEditingUser(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                Simpan Akses
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* Lock / Unlock Reason Modal */}
            <Modal
                open={lockAction !== null}
                onClose={() => setLockAction(null)}
                size="sm"
                tone={lockAction?.mode === 'lock' ? 'warning' : 'default'}
                title={
                    lockAction
                        ? `${lockAction.mode === 'lock' ? 'Kunci' : 'Buka Kunci'} Periode ${lockAction.period.code}`
                        : ''
                }
            >
                {lockAction && (
                    <form onSubmit={handleLockSubmit} className="space-y-4">
                        <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                            {lockAction.mode === 'lock'
                                ? 'Mengunci periode akan membekukan seluruh data absensi, produksi, QC, K3, dan 5R pada rentang tanggal periode tersebut.'
                                : 'Membuka kunci mengizinkan kembali koreksi dan input transaksi periode ini.'}
                        </p>
                        <div>
                            <label className="block font-medium mb-1">Alasan (min 5 karakter)</label>
                            <textarea
                                rows={3}
                                required
                                minLength={5}
                                value={lockReason}
                                onChange={(e) => setLockReason(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        {(errors.reason || errors.period) && (
                            <p className="text-xs text-red-600">
                                {errors.reason ?? errors.period}
                            </p>
                        )}
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setLockAction(null)}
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

            {/* Edit Period Modal */}
            <Modal
                open={editingPeriod !== null}
                onClose={() => setEditingPeriod(null)}
                size="md"
                title={editingPeriod ? `Ubah Periode ${editingPeriod.code}` : ''}
                subtitle="Hanya periode berstatus terbuka (open/reopened) yang dapat diubah."
            >
                {editingPeriod && (
                    <form onSubmit={handleUpdatePeriod} className="space-y-4">
                        <div>
                            <label className="block font-medium mb-1">Nama Periode *</label>
                            <input
                                type="text"
                                required
                                value={editPeriodForm.name}
                                onChange={(e) =>
                                    setEditPeriodForm({ ...editPeriodForm, name: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Tipe</label>
                                <select
                                    value={editPeriodForm.period_type}
                                    onChange={(e) =>
                                        setEditPeriodForm({
                                            ...editPeriodForm,
                                            period_type: e.target.value,
                                        })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="monthly">Bulanan</option>
                                    <option value="quarterly">Kuartalan</option>
                                    <option value="annual">Tahunan</option>
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Tanggal Mulai *</label>
                                <input
                                    type="date"
                                    required
                                    value={editPeriodForm.start_date}
                                    onChange={(e) =>
                                        setEditPeriodForm({
                                            ...editPeriodForm,
                                            start_date: e.target.value,
                                        })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Tanggal Selesai *</label>
                                <input
                                    type="date"
                                    required
                                    value={editPeriodForm.end_date}
                                    onChange={(e) =>
                                        setEditPeriodForm({
                                            ...editPeriodForm,
                                            end_date: e.target.value,
                                        })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                        </div>
                        {(errors.name ||
                            errors.period_type ||
                            errors.start_date ||
                            errors.end_date ||
                            errors.period) && (
                            <p className="text-xs text-red-600">
                                {errors.name ??
                                    errors.period_type ??
                                    errors.start_date ??
                                    errors.end_date ??
                                    errors.period}
                            </p>
                        )}
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setEditingPeriod(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                Simpan Perubahan
                            </button>
                        </div>
                    </form>
                )}
            </Modal>
        </div>
    );
}
