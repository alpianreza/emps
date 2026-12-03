import { Form, Link, usePage } from '@inertiajs/react';

export interface SharedUser {
    id: number;
    name: string;
    email: string | null;
    username: string | null;
    employee_id?: number | null;
    must_change_password?: boolean;
    roles: string[];
    permissions: string[];
}

interface SharedProps {
    auth: { user: SharedUser | null };
    [key: string]: unknown;
}

interface AppHeaderProps {
    active:
        | 'dashboard'
        | 'profile'
        | 'password'
        | 'organization'
        | 'employees'
        | 'history'
        | 'hrd'
        | 'production'
        | 'qc'
        | 'ie'
        | 'hse'
        | 'five_s'
        | 'scoring'
        | 'historical'
        | 'permanent'
        | 'ranking'
        | 'reports'
        | 'kpi'
        | 'corrections'
        | 'anomalies'
        | 'audit'
        | 'settings';
}

export default function AppHeader({ active }: AppHeaderProps) {
    const { auth } = usePage<SharedProps>().props;
    const user = auth.user;
    const isSuperAdmin = user?.roles.includes('Super Admin') ?? false;
    const isSelfOnly = (user?.roles.length ?? 0) > 0 && (user?.roles.every((r) => r === 'Employee') ?? false);
    const hasPerm = (perm: string) => isSuperAdmin || (user?.permissions.includes(perm) ?? false);

    const navItems = [
        { id: 'dashboard', href: '/dashboard', label: 'Dashboard', show: !isSelfOnly },
        {
            id: 'profile',
            href: '/my-profile',
            label: 'Profil Saya',
            show: user?.employee_id != null,
        },
        {
            id: 'organization',
            href: '/organization',
            label: 'Organisasi',
            show: hasPerm('organization.view'),
        },
        {
            id: 'employees',
            href: '/employees',
            label: 'Karyawan',
            show: hasPerm('employees.view-any'),
        },
        {
            id: 'history',
            href: '/employment-history',
            label: 'Riwayat Mutasi',
            show: hasPerm('movements.view-any'),
        },
        {
            id: 'hrd',
            href: '/hrd',
            label: 'HRD',
            show: hasPerm('hrd.view'),
        },
        {
            id: 'production',
            href: '/production',
            label: 'Produksi',
            show: hasPerm('production.view'),
        },
        {
            id: 'qc',
            href: '/qc',
            label: 'QC',
            show: hasPerm('qc.view'),
        },
        {
            id: 'ie',
            href: '/ie',
            label: 'IE & Skill',
            show: hasPerm('ie.view'),
        },
        {
            id: 'hse',
            href: '/hse',
            label: 'K3 / HSE',
            show: hasPerm('hse.view'),
        },
        {
            id: 'five_s',
            href: '/five-s',
            label: 'Audit 5R',
            show: hasPerm('five-s.view'),
        },
        {
            id: 'scoring',
            href: '/scoring',
            label: 'Mesin Skor',
            show: hasPerm('scoring.view'),
        },
        {
            id: 'historical',
            href: '/historical-performance',
            label: 'Histori',
            show: hasPerm('scoring.view'),
        },
        {
            id: 'permanent',
            href: '/permanent-recommendations',
            label: 'Rekomendasi PKWTT',
            show: hasPerm('kartap.view'),
        },
        {
            id: 'ranking',
            href: '/ranking',
            label: 'Peringkat',
            show: hasPerm('ranking.view'),
        },
        {
            id: 'reports',
            href: '/reports',
            label: 'Laporan',
            show: hasPerm('reports.view'),
        },
        {
            id: 'kpi',
            href: '/kpi',
            label: 'KPI',
            show: hasPerm('kpi.view'),
        },
        {
            id: 'corrections',
            href: '/corrections',
            label: 'Koreksi',
            show:
                hasPerm('corrections.submit') ||
                hasPerm('corrections.view-any') ||
                hasPerm('corrections.approve'),
        },
        {
            id: 'anomalies',
            href: '/anomalies',
            label: 'Anomali',
            show: hasPerm('anomalies.view'),
        },
        {
            id: 'audit',
            href: '/audit-logs',
            label: 'Audit Log',
            show: hasPerm('audit-logs.view'),
        },
        {
            id: 'settings',
            href: '/settings',
            label: 'Pengaturan',
            show:
                hasPerm('settings.manage') ||
                hasPerm('users.manage') ||
                hasPerm('periods.manage') ||
                hasPerm('periods.lock') ||
                hasPerm('periods.unlock'),
        },
    ] as const;

    return (
        <header className="bg-white border-b border-slate-200">
            <div className="max-w-7xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
                <div className="flex items-center gap-6 overflow-x-auto">
                    <Link href="/dashboard" className="flex items-center gap-3 shrink-0">
                        <img
                            src="/images/logo-yhs-icon.png"
                            alt="YHS"
                            className="h-8 w-8 object-contain"
                        />
                        <div className="hidden md:block">
                            <p className="text-sm font-semibold text-slate-900 leading-tight">
                                EPMS PT YoungHyun Star
                            </p>
                            <p className="text-[11px] text-slate-500">Laravel for Rust</p>
                        </div>
                    </Link>

                    <nav className="flex items-center gap-1 text-xs font-medium shrink-0">
                        {navItems
                            .filter((item) => item.show)
                            .map((item) => (
                                <Link
                                    key={item.id}
                                    href={item.href}
                                    className={`rounded-lg px-3 py-1.5 transition-colors ${
                                        active === item.id
                                            ? 'bg-slate-900 text-white'
                                            : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                                    }`}
                                >
                                    {item.label}
                                </Link>
                            ))}
                    </nav>
                </div>

                <div className="flex items-center gap-4 shrink-0">
                    {user && (
                        <div className="text-right hidden sm:block">
                            <p className="text-xs font-semibold text-slate-900">{user.name}</p>
                            <p className="text-[11px] text-slate-500 font-mono">
                                {user.username ?? user.email}
                            </p>
                        </div>
                    )}
                    <Link
                        href="/change-password"
                        className={`rounded-lg border px-2.5 py-1.5 text-xs font-medium ${
                            active === 'password'
                                ? 'border-slate-900 bg-slate-900 text-white'
                                : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'
                        }`}
                    >
                        Sandiku
                    </Link>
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
    );
}
