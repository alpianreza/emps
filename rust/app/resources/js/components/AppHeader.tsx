import { Form, Link, usePage } from '@inertiajs/react';
import {
    Award,
    Briefcase,
    Building2,
    Calculator,
    CalendarRange,
    ChevronDown,
    ChevronRight,
    ClipboardCheck,
    Factory,
    FilePenLine,
    FileSpreadsheet,
    GitBranch,
    HardHat,
    IdCard,
    KeyRound,
    Layers,
    LayoutDashboard,
    LogOut,
    type LucideIcon,
    Menu,
    Microscope,
    PanelLeftClose,
    PanelLeftOpen,
    Settings,
    ShieldAlert,
    ShieldCheck,
    SlidersHorizontal,
    Sparkles,
    TrendingUp,
    Trophy,
    Users,
    X,
} from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import GlobalToast from './GlobalToast';

let pendingShellCleanupRaf: number | null = null;
let savedDesktopNavScrollTop = 0;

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

export type ActiveNavId =
    | 'dashboard'
    | 'profile'
    | 'password'
    | 'organization'
    | 'employees'
    | 'history'
    | 'hrd'
    | 'holidays'
    | 'office_reviews'
    | 'production'
    | 'qc'
    | 'ie'
    | 'hse'
    | 'five_s'
    | 'scoring'
    | 'periods'
    | 'historical'
    | 'permanent'
    | 'ranking'
    | 'reports'
    | 'kpi'
    | 'corrections'
    | 'anomalies'
    | 'audit'
    | 'settings';

interface AppHeaderProps {
    active: ActiveNavId;
}

interface NavItem {
    id: ActiveNavId;
    href: string;
    label: string;
    icon: LucideIcon;
    show: boolean;
}

interface NavSection {
    title: string;
    items: NavItem[];
}

const STORAGE_KEY = 'epms.sidebar.collapsed';

function readInitialCollapsed(): boolean {
    if (typeof window === 'undefined') return false;
    try {
        return window.localStorage.getItem(STORAGE_KEY) === '1';
    } catch {
        return false;
    }
}

function getInitials(name: string | undefined): string {
    if (!name) return 'U';
    const parts = name.trim().split(/\s+/).filter(Boolean);
    if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
    return `${parts[0][0] ?? ''}${parts[parts.length - 1][0] ?? ''}`.toUpperCase();
}

export default function AppHeader({ active }: AppHeaderProps) {
    const { auth } = usePage<SharedProps>().props;
    const user = auth.user;
    const isSuperAdmin = user?.roles.includes('Super Admin') ?? false;
    const isSelfOnly =
        (user?.roles.length ?? 0) > 0 && (user?.roles.every((r) => r === 'Employee') ?? false);
    const hasPerm = (perm: string) => isSuperAdmin || (user?.permissions.includes(perm) ?? false);

    const [collapsed, setCollapsed] = useState<boolean>(readInitialCollapsed);
    const [mobileOpen, setMobileOpen] = useState(false);
    const [userMenuOpen, setUserMenuOpen] = useState(false);
    const desktopNavRef = useRef<HTMLElement | null>(null);
    const userMenuRef = useRef<HTMLDivElement | null>(null);

    // Keep sidebar shell layout class continuous across Inertia SPA page transitions (zero 1-frame jump)
    useLayoutEffect(() => {
        const root = document.documentElement;
        if (pendingShellCleanupRaf !== null) {
            window.cancelAnimationFrame(pendingShellCleanupRaf);
            pendingShellCleanupRaf = null;
        }
        root.classList.add('epms-has-sidebar');
        root.dataset.sidebarCollapsed = collapsed ? 'true' : 'false';
        const raf = window.requestAnimationFrame(() => {
            root.classList.add('epms-sidebar-animate');
        });
        if (desktopNavRef.current && savedDesktopNavScrollTop > 0) {
            desktopNavRef.current.scrollTop = savedDesktopNavScrollTop;
        }
        return () => {
            window.cancelAnimationFrame(raf);
            pendingShellCleanupRaf = window.requestAnimationFrame(() => {
                pendingShellCleanupRaf = null;
                if (!document.querySelector('[data-epms-shell]')) {
                    root.classList.remove('epms-has-sidebar', 'epms-sidebar-animate');
                }
            });
        };
    }, []);

    // Sync collapsed state when user toggles rail width
    useEffect(() => {
        document.documentElement.dataset.sidebarCollapsed = collapsed ? 'true' : 'false';
        try {
            window.localStorage.setItem(STORAGE_KEY, collapsed ? '1' : '0');
        } catch {
            // Ignore storage restrictions
        }
    }, [collapsed]);

    // Close mobile drawer & user dropdown on route/active change
    useEffect(() => {
        setMobileOpen(false);
        setUserMenuOpen(false);
    }, [active]);

    // Click-outside & Escape close for headbar user dropdown
    useEffect(() => {
        if (!userMenuOpen) return;
        function onPointerDown(e: MouseEvent) {
            if (userMenuRef.current && !userMenuRef.current.contains(e.target as Node)) {
                setUserMenuOpen(false);
            }
        }
        function onKeyDown(e: KeyboardEvent) {
            if (e.key === 'Escape') {
                setUserMenuOpen(false);
            }
        }
        document.addEventListener('mousedown', onPointerDown);
        document.addEventListener('keydown', onKeyDown);
        return () => {
            document.removeEventListener('mousedown', onPointerDown);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [userMenuOpen]);

    // Escape key & body scroll lock for mobile drawer
    useEffect(() => {
        if (!mobileOpen) return;
        const prevOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';

        function onKeyDown(e: KeyboardEvent) {
            if (e.key === 'Escape') {
                setMobileOpen(false);
            }
        }
        document.addEventListener('keydown', onKeyDown);
        return () => {
            document.body.style.overflow = prevOverflow;
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [mobileOpen]);

    const sections: NavSection[] = [
        {
            title: 'Ringkasan',
            items: [
                {
                    id: 'dashboard',
                    href: '/dashboard',
                    label: 'Dashboard',
                    icon: LayoutDashboard,
                    show: !isSelfOnly,
                },
            ],
        },
        {
            title: 'Manajemen SDM',
            items: [
                {
                    id: 'employees',
                    href: '/employees',
                    label: 'Master Karyawan',
                    icon: Users,
                    show: hasPerm('employees.view-any'),
                },
                {
                    id: 'history',
                    href: '/employment-history',
                    label: 'Riwayat Mutasi',
                    icon: GitBranch,
                    show: hasPerm('movements.view-any'),
                },
                {
                    id: 'holidays',
                    href: '/hrd/holidays',
                    label: 'Kalender Hari Libur',
                    icon: CalendarRange,
                    show: hasPerm('hrd.view'),
                },
                {
                    id: 'profile',
                    href: '/my-profile',
                    label: 'Profil & Histori Saya',
                    icon: IdCard,
                    show: user?.employee_id != null,
                },
            ],
        },
        {
            title: 'Organisasi & KPI',
            items: [
                {
                    id: 'organization',
                    href: '/organization',
                    label: 'Struktur Organisasi',
                    icon: Building2,
                    show: hasPerm('organization.view'),
                },
                {
                    id: 'kpi',
                    href: '/kpi',
                    label: 'Konfigurasi KPI',
                    icon: SlidersHorizontal,
                    show: hasPerm('kpi.view'),
                },
            ],
        },
        {
            title: 'Penilaian Operasional',
            items: [
                {
                    id: 'hrd',
                    href: '/hrd',
                    label: 'Penilaian HRD',
                    icon: ClipboardCheck,
                    show: hasPerm('hrd.view'),
                },
                {
                    id: 'office_reviews',
                    href: '/office-reviews',
                    label: 'Kinerja Office & Staf',
                    icon: Briefcase,
                    show: hasPerm('hrd.view') || hasPerm('production.view') || hasPerm('scoring.view'),
                },
                {
                    id: 'production',
                    href: '/production',
                    label: 'Penilaian Produksi',
                    icon: Factory,
                    show: hasPerm('production.view'),
                },
                {
                    id: 'qc',
                    href: '/qc',
                    label: 'Penilaian QC',
                    icon: Microscope,
                    show: hasPerm('qc.view'),
                },
                {
                    id: 'ie',
                    href: '/ie',
                    label: 'IE & Skill Matrix',
                    icon: Layers,
                    show: hasPerm('ie.view'),
                },
                {
                    id: 'hse',
                    href: '/hse',
                    label: 'Penilaian K3 / HSE',
                    icon: HardHat,
                    show: hasPerm('hse.view'),
                },
                {
                    id: 'five_s',
                    href: '/five-s',
                    label: 'Audit 5R',
                    icon: Sparkles,
                    show: hasPerm('five-s.view'),
                },
            ],
        },
        {
            title: 'Evaluasi & Keputusan',
            items: [
                {
                    id: 'scoring',
                    href: '/scoring',
                    label: 'Mesin Skor Otomatis',
                    icon: Calculator,
                    show: hasPerm('scoring.view'),
                },
                {
                    id: 'periods',
                    href: '/settings?tab=periods',
                    label: 'Periode Penilaian',
                    icon: CalendarRange,
                    show:
                        hasPerm('periods.manage') ||
                        hasPerm('periods.lock') ||
                        hasPerm('periods.unlock'),
                },
                {
                    id: 'historical',
                    href: '/historical-performance',
                    label: 'Histori Performa',
                    icon: TrendingUp,
                    show: hasPerm('scoring.view'),
                },
                {
                    id: 'permanent',
                    href: '/permanent-recommendations',
                    label: 'Rekomendasi PKWTT',
                    icon: Award,
                    show: hasPerm('kartap.view'),
                },
                {
                    id: 'ranking',
                    href: '/ranking',
                    label: 'Peringkat Karyawan',
                    icon: Trophy,
                    show: hasPerm('ranking.view'),
                },
                {
                    id: 'reports',
                    href: '/reports',
                    label: 'Pusat Laporan PDF/Excel',
                    icon: FileSpreadsheet,
                    show: hasPerm('reports.view'),
                },
            ],
        },
        {
            title: 'Tata Kelola & Integritas',
            items: [
                {
                    id: 'corrections',
                    href: '/corrections',
                    label: 'Koreksi & Persetujuan',
                    icon: FilePenLine,
                    show:
                        hasPerm('corrections.submit') ||
                        hasPerm('corrections.view-any') ||
                        hasPerm('corrections.approve'),
                },
                {
                    id: 'anomalies',
                    href: '/anomalies',
                    label: 'Integritas & Anomali',
                    icon: ShieldAlert,
                    show: hasPerm('anomalies.view'),
                },
                {
                    id: 'audit',
                    href: '/audit-logs',
                    label: 'Jejak Audit',
                    icon: ShieldCheck,
                    show: hasPerm('audit-logs.view'),
                },
                {
                    id: 'settings',
                    href: '/settings',
                    label: 'Pengaturan Sistem',
                    icon: Settings,
                    show:
                        hasPerm('settings.manage') ||
                        hasPerm('users.manage') ||
                        hasPerm('periods.manage') ||
                        hasPerm('periods.lock') ||
                        hasPerm('periods.unlock'),
                },
            ],
        },
    ];

    const visibleSections = sections
        .map((sec) => ({ ...sec, items: sec.items.filter((i) => i.show) }))
        .filter((sec) => sec.items.length > 0);

    // Derive contextual breadcrumb for sticky headbar
    let activeGroup = 'EPMS';
    let activeLabel = 'Dashboard';
    if (active === 'password') {
        activeGroup = 'Akun & Keamanan';
        activeLabel = 'Ubah Kata Sandi';
    } else {
        for (const sec of sections) {
            const match = sec.items.find((i) => i.id === active);
            if (match) {
                activeGroup = sec.title;
                activeLabel = match.label;
                break;
            }
        }
    }

    const primaryRole = user?.roles[0] ?? 'Pengguna';
    const homeHref = isSelfOnly ? '/my-profile' : '/dashboard';

    function renderSidebarInner(isCompact: boolean, isMobile = false) {
        return (
            <div className="flex h-full flex-col bg-white">
                {/* Brand bar — exact 56px height matching sticky headbar */}
                <div
                    className={`flex h-14 shrink-0 items-center border-b border-[#E4E7EC] ${
                        isCompact ? 'justify-center px-2' : 'justify-between px-4'
                    }`}
                >
                    <Link
                        href={homeHref}
                        title="EPMS — PT YoungHyun Star"
                        className={`flex items-center gap-2.5 min-w-0 rounded-lg transition-opacity hover:opacity-90 ${
                            isCompact ? 'justify-center' : ''
                        }`}
                    >
                        <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-[#D8E5F8] bg-[#EEF4FC] p-1">
                            <img
                                src="/images/logo-yhs-icon.png"
                                alt="YHS"
                                className="h-full w-full object-contain"
                            />
                        </div>
                        {!isCompact && (
                            <div className="min-w-0">
                                <p className="truncate text-[13.5px] font-bold tracking-[-0.015em] text-slate-900 leading-tight">
                                    EPMS
                                </p>
                                <p className="truncate text-[11px] font-medium text-slate-500 leading-tight">
                                    PT YoungHyun Star
                                </p>
                            </div>
                        )}
                    </Link>

                    {isMobile && (
                        <button
                            type="button"
                            onClick={() => setMobileOpen(false)}
                            aria-label="Tutup menu navigasi"
                            className="inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-900 cursor-pointer"
                        >
                            <X className="h-4 w-4" aria-hidden="true" />
                        </button>
                    )}
                </div>

                {/* Scrollable grouped menu */}
                <nav
                    ref={isMobile ? undefined : desktopNavRef}
                    onScroll={
                        isMobile
                            ? undefined
                            : (e) => {
                                  savedDesktopNavScrollTop = e.currentTarget.scrollTop;
                              }
                    }
                    aria-label="Navigasi utama"
                    className={`epms-scroll-thin flex-1 overflow-y-auto py-4 ${
                        isCompact ? 'px-2 space-y-2' : 'px-3 space-y-5'
                    }`}
                >
                    {visibleSections.map((section, idx) => (
                        <div key={section.title}>
                            {isCompact ? (
                                idx > 0 && (
                                    <div
                                        className="mx-2 mb-2 h-px bg-[#E4E7EC]"
                                        aria-hidden="true"
                                    />
                                )
                            ) : (
                                <p className="px-2.5 mb-1.5 text-[10.5px] font-semibold uppercase tracking-[0.07em] text-slate-400 select-none">
                                    {section.title}
                                </p>
                            )}
                            <ul className="space-y-0.5">
                                {section.items.map((item) => {
                                    const Icon = item.icon;
                                    const isActive = active === item.id;
                                    return (
                                        <li key={item.id}>
                                            <Link
                                                href={item.href}
                                                onClick={
                                                    isMobile
                                                        ? () => setMobileOpen(false)
                                                        : undefined
                                                }
                                                title={isCompact ? item.label : undefined}
                                                aria-label={isCompact ? item.label : undefined}
                                                aria-current={isActive ? 'page' : undefined}
                                                className={`group relative flex items-center rounded-lg text-[13px] transition-colors ${
                                                    isCompact
                                                        ? 'h-9 w-full justify-center px-0'
                                                        : 'gap-2.5 px-2.5 py-2'
                                                } ${
                                                    isActive
                                                        ? 'bg-[#EEF4FC] font-semibold text-[#163C72]'
                                                        : 'font-medium text-slate-600 hover:bg-slate-100/80 hover:text-slate-900'
                                                }`}
                                            >
                                                {isActive && !isCompact && (
                                                    <span
                                                        aria-hidden="true"
                                                        className="absolute left-0 top-1.5 bottom-1.5 w-[3px] rounded-r-full bg-[#1E4D8C]"
                                                    />
                                                )}
                                                <Icon
                                                    aria-hidden="true"
                                                    className={`h-4 w-4 shrink-0 transition-colors ${
                                                        isActive
                                                            ? 'text-[#1E4D8C]'
                                                            : 'text-slate-400 group-hover:text-slate-700'
                                                    }`}
                                                />
                                                {!isCompact && (
                                                    <span className="truncate">{item.label}</span>
                                                )}
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    ))}
                </nav>

                {/* User identity footer */}
                {user && (
                    <div
                        className={`shrink-0 border-t border-[#E4E7EC] bg-[#FAFBFD] ${
                            isCompact ? 'p-2 flex justify-center' : 'px-3.5 py-3'
                        }`}
                    >
                        <div
                            className={`flex items-center ${isCompact ? 'justify-center' : 'gap-2.5 min-w-0'}`}
                            title={
                                isCompact
                                    ? `${user.name} (${primaryRole})`
                                    : undefined
                            }
                        >
                            <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#1E4D8C] text-[11px] font-semibold tracking-wide text-white">
                                {getInitials(user.name)}
                            </div>
                            {!isCompact && (
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-xs font-semibold text-slate-900 leading-tight">
                                        {user.name}
                                    </p>
                                    <p className="truncate font-mono text-[11px] text-slate-500 leading-tight mt-0.5">
                                        {user.username ?? user.email ?? primaryRole}
                                    </p>
                                </div>
                            )}
                        </div>
                    </div>
                )}
            </div>
        );
    }

    return (
        <div data-epms-shell="" className="contents">
            {/* Desktop fixed left sidebar */}
            <aside
                aria-label="Sidebar navigasi"
                style={{ width: 'var(--epms-sidebar-w)' }}
                className="fixed inset-y-0 left-0 z-30 hidden lg:flex flex-col border-r border-[#E4E7EC] bg-white transition-[width] duration-180 ease-out"
            >
                {renderSidebarInner(collapsed, false)}
            </aside>

            {/* Mobile slide-over drawer */}
            {mobileOpen &&
                typeof document !== 'undefined' &&
                createPortal(
                    <div
                        className="epms-backdrop fixed inset-0 z-50 flex lg:hidden bg-slate-950/45 backdrop-blur-[2px]"
                        onClick={(e) => {
                            if (e.target === e.currentTarget) setMobileOpen(false);
                        }}
                    >
                        <aside
                            role="dialog"
                            aria-modal="true"
                            aria-label="Menu navigasi"
                            className="epms-drawer-panel relative flex h-full w-[280px] max-w-[85vw] flex-col border-r border-[#E4E7EC] bg-white shadow-2xl"
                        >
                            {renderSidebarInner(false, true)}
                        </aside>
                    </div>,
                    document.body,
                )}

            {/* Sticky Top Headbar */}
            <header className="sticky top-0 z-20 h-14 border-b border-[#E4E7EC] bg-white/95 backdrop-blur-xs">
                <div className="flex h-full items-center justify-between gap-3 px-4 sm:px-6">
                    {/* Left: Mobile trigger / Desktop collapse toggle + Breadcrumb */}
                    <div className="flex min-w-0 items-center gap-2.5">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(true)}
                            aria-label="Buka menu navigasi"
                            aria-expanded={mobileOpen}
                            className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-[#E4E7EC] bg-white text-slate-600 transition-colors hover:bg-slate-50 hover:text-slate-900 lg:hidden cursor-pointer"
                        >
                            <Menu className="h-4 w-4" aria-hidden="true" />
                        </button>

                        <button
                            type="button"
                            onClick={() => setCollapsed((prev) => !prev)}
                            aria-label={collapsed ? 'Perluas sidebar' : 'Perkecil sidebar'}
                            title={collapsed ? 'Perluas sidebar' : 'Perkecil sidebar'}
                            className="hidden lg:inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-900 cursor-pointer"
                        >
                            {collapsed ? (
                                <PanelLeftOpen className="h-4 w-4" aria-hidden="true" />
                            ) : (
                                <PanelLeftClose className="h-4 w-4" aria-hidden="true" />
                            )}
                        </button>

                        <span
                            className="hidden sm:block h-4 w-px bg-[#E4E7EC] shrink-0"
                            aria-hidden="true"
                        />

                        <nav
                            aria-label="Breadcrumb"
                            className="flex min-w-0 items-center gap-1.5 text-sm"
                        >
                            <span className="hidden sm:inline truncate text-xs font-medium text-slate-500">
                                {activeGroup}
                            </span>
                            <ChevronRight
                                className="hidden sm:inline h-3.5 w-3.5 shrink-0 text-slate-400"
                                aria-hidden="true"
                            />
                            <span className="truncate text-[13.5px] font-semibold tracking-[-0.01em] text-slate-900">
                                {activeLabel}
                            </span>
                        </nav>
                    </div>

                    {/* Right: User Account Dropdown (Profile, Change Password, Logout) */}
                    {user && (
                        <div ref={userMenuRef} className="relative shrink-0">
                            <button
                                type="button"
                                onClick={() => setUserMenuOpen((prev) => !prev)}
                                aria-haspopup="menu"
                                aria-expanded={userMenuOpen}
                                className={`inline-flex h-9 items-center gap-2 rounded-lg border px-2 py-1 text-left transition-colors cursor-pointer ${
                                    userMenuOpen || active === 'password'
                                        ? 'border-[#1E4D8C]/40 bg-[#EEF4FC]/70 text-slate-900'
                                        : 'border-[#E4E7EC] bg-white text-slate-700 hover:border-[#CBD2DC] hover:bg-slate-50'
                                }`}
                            >
                                <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-md bg-[#1E4D8C] text-[10px] font-semibold tracking-wide text-white">
                                    {getInitials(user.name)}
                                </span>
                                <span className="hidden sm:flex flex-col leading-tight max-w-[150px]">
                                    <span className="truncate text-xs font-semibold text-slate-900">
                                        {user.name}
                                    </span>
                                    <span className="truncate text-[10px] font-medium text-[#1E4D8C]">
                                        {primaryRole}
                                    </span>
                                </span>
                                <ChevronDown
                                    aria-hidden="true"
                                    className={`h-3.5 w-3.5 shrink-0 text-slate-400 transition-transform duration-150 ${
                                        userMenuOpen ? 'rotate-180 text-[#1E4D8C]' : ''
                                    }`}
                                />
                            </button>

                            {userMenuOpen && (
                                <div
                                    role="menu"
                                    aria-label="Menu akun pengguna"
                                    className="absolute right-0 mt-2 w-60 origin-top-right rounded-xl border border-[#E4E7EC] bg-white shadow-lg ring-1 ring-slate-950/5 z-40 overflow-hidden"
                                >
                                    <div className="border-b border-[#E4E7EC] bg-[#FAFBFD] px-3.5 py-2.5">
                                        <p className="truncate text-xs font-semibold text-slate-900">
                                            {user.name}
                                        </p>
                                        <p className="truncate font-mono text-[11px] text-slate-500 mt-0.5">
                                            {user.username ?? user.email ?? primaryRole}
                                        </p>
                                        <span className="mt-1.5 inline-flex items-center gap-1.5 rounded-md border border-[#D8E5F8] bg-[#EEF4FC] px-2 py-0.5 text-[10px] font-semibold text-[#1E4D8C]">
                                            <span
                                                className="h-1.5 w-1.5 rounded-full bg-[#1E4D8C]"
                                                aria-hidden="true"
                                            />
                                            {primaryRole}
                                        </span>
                                    </div>

                                    <div className="p-1.5 space-y-0.5">
                                        {user.employee_id != null && (
                                            <Link
                                                href="/my-profile"
                                                role="menuitem"
                                                onClick={() => setUserMenuOpen(false)}
                                                className={`flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-xs font-medium transition-colors ${
                                                    active === 'profile'
                                                        ? 'bg-[#EEF4FC] text-[#1E4D8C] font-semibold'
                                                        : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900'
                                                }`}
                                            >
                                                <IdCard
                                                    className="h-3.5 w-3.5 shrink-0"
                                                    aria-hidden="true"
                                                />
                                                <span>Profil &amp; Histori Saya</span>
                                            </Link>
                                        )}

                                        <Link
                                            href="/change-password"
                                            role="menuitem"
                                            onClick={() => setUserMenuOpen(false)}
                                            className={`flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-xs font-medium transition-colors ${
                                                active === 'password'
                                                    ? 'bg-[#EEF4FC] text-[#1E4D8C] font-semibold'
                                                    : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900'
                                            }`}
                                        >
                                            <KeyRound
                                                className="h-3.5 w-3.5 shrink-0"
                                                aria-hidden="true"
                                            />
                                            <span>Ubah Kata Sandi</span>
                                        </Link>
                                    </div>

                                    <div className="border-t border-[#E4E7EC] p-1.5">
                                        <Form action="/logout" method="post">
                                            {({ processing }) => (
                                                <button
                                                    type="submit"
                                                    role="menuitem"
                                                    disabled={processing}
                                                    className="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-xs font-medium text-red-700 transition-colors hover:bg-red-50 cursor-pointer disabled:opacity-50"
                                                >
                                                    <LogOut
                                                        className="h-3.5 w-3.5 shrink-0"
                                                        aria-hidden="true"
                                                    />
                                                    <span>{processing ? 'Keluar...' : 'Keluar'}</span>
                                                </button>
                                            )}
                                        </Form>
                                    </div>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </header>

            {/* Mandatory password-change notice banner */}
            {user?.must_change_password && active !== 'password' && (
                <div
                    role="status"
                    className="border-b border-amber-200 bg-amber-50 px-4 sm:px-6 py-2.5"
                >
                    <div className="max-w-7xl mx-auto flex flex-wrap items-center justify-between gap-2 text-xs text-amber-900">
                        <div className="flex items-center gap-2">
                            <ShieldAlert
                                className="h-4 w-4 shrink-0 text-amber-600"
                                aria-hidden="true"
                            />
                            <span>
                                <strong>Keamanan Akun:</strong> Anda masih menggunakan kata sandi
                                awal. Mohon segera perbarui kata sandi Anda.
                            </span>
                        </div>
                        <Link
                            href="/change-password"
                            className="inline-flex items-center rounded-md bg-amber-700 px-2.5 py-1 text-[11px] font-semibold text-white transition-colors hover:bg-amber-800"
                        >
                            Ubah Sandi Sekarang
                        </Link>
                    </div>
                </div>
            )}
            <GlobalToast />
        </div>
    );
}
