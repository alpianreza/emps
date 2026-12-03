import { Head, Link, usePage } from '@inertiajs/react';
import AppHeader, { type SharedUser } from '../components/AppHeader';

interface PageProps {
    auth: {
        user: SharedUser | null;
    };
    roles: string[];
    permissionsCount: number;
    laravelVersion: string;
    [key: string]: unknown;
}

export default function Dashboard({ roles, permissionsCount, laravelVersion }: PageProps) {
    const { auth } = usePage<PageProps>().props;
    const user = auth.user;
    const isSuperAdmin = roles.includes('Super Admin');
    const can = (perm: string) => isSuperAdmin || (user?.permissions.includes(perm) ?? false);

    const modules = [
        {
            href: '/hrd',
            title: 'Penilaian HRD (Data-Driven)',
            desc: 'Skor 7-indikator eksak, impor log mesin fingerprint CSV, dan Dry-Run rekonsiliasi rekap absen (.xlsx).',
            badge: 'Wave 1',
            show: can('hrd.view'),
        },
        {
            href: '/organization',
            title: 'Struktur Organisasi',
            desc: 'Master Departemen, Bagian / Section, Jabatan (Job Family KPI), dan Lokasi Kerja.',
            badge: 'Wave 2',
            show: can('organization.view'),
        },
        {
            href: '/employees',
            title: 'Master Karyawan & Masterlist',
            desc: 'Direktori karyawan, pencatatan mutasi historis, dan impor Masterlist Excel HRD.',
            badge: 'Wave 2',
            show: can('employees.view-any'),
        },
        {
            href: '/employment-history',
            title: 'Riwayat Mutasi Historis',
            desc: 'Timeline immutable penerimaan, mutasi, promosi, dan perubahan status hubungan kerja.',
            badge: 'Wave 2',
            show: can('movements.view-any'),
        },
        {
            href: '/kpi',
            title: 'Konfigurasi KPI & Bobot',
            desc: 'Profil jabatan, bobot modul tepat 100.00%, versi rumus immutable, dan sinkronisasi mode SMV.',
            badge: 'Wave 3',
            show: can('kpi.view'),
        },
        {
            href: '/production',
            title: 'Penilaian Produksi & Line',
            desc: 'Pencapaian target & produktivitas manpower Line (Non-SMV) maupun Earned SMV individu.',
            badge: 'Wave 4',
            show: can('production.view'),
        },
        {
            href: '/qc',
            title: 'Quality Control (QC)',
            desc: 'Defect aktual, First Pass Yield (FPY), dan rework murni oleh Inspektor QC.',
            badge: 'Wave 4',
            show: can('qc.view'),
        },
        {
            href: '/ie',
            title: 'IE & Skill Matrix (L0–L4)',
            desc: 'Asesmen kompetensi terverifikasi berkala, skill matrix, dan standar SMV.',
            badge: 'Wave 4',
            show: can('ie.view'),
        },
        {
            href: '/hse',
            title: 'K3 / Safety Inspection (HSE)',
            desc: 'Checklist keselamatan 6-item, APD, kepatuhan SOP, dan verifikasi pelanggaran K3.',
            badge: 'Wave 4',
            show: can('hse.view'),
        },
        {
            href: '/five-s',
            title: 'Audit 5R (Ringkas–Rajin)',
            desc: 'Checklist 5 pilar × 4 item objektif serta tindak lanjut temuan operasional.',
            badge: 'Wave 4',
            show: can('five-s.view'),
        },
        {
            href: '/corrections',
            title: 'Pengajuan Koreksi Data',
            desc: 'Permintaan koreksi ter-whitelist dengan bukti SHA-256 wajib & approval 2-tahap HRD Manager → Manajemen.',
            badge: 'Wave 3',
            show:
                can('corrections.submit') ||
                can('corrections.view-any') ||
                can('corrections.approve'),
        },
        {
            href: '/audit-logs',
            title: 'Audit Log Sistem (Immutable)',
            desc: 'Pencarian & pemeriksaan JSON diff aktivitas kritis pada sistem EPMS.',
            badge: 'Wave 3',
            show: can('audit-logs.view'),
        },
        {
            href: '/settings',
            title: 'Pengaturan, RBAC & Periode',
            desc: 'Syarat Karyawan Tetap (PKWTT), manajemen role RBAC, sakelar SMV, dan kunci/buka periode.',
            badge: 'Wave 3',
            show:
                can('settings.manage') ||
                can('users.manage') ||
                can('periods.manage') ||
                can('periods.lock') ||
                can('periods.unlock'),
        },
    ].filter((m) => m.show);

    return (
        <>
            <Head title="Dashboard — EPMS | PT YoungHyun Star" />
            <div className="min-h-screen bg-slate-50">
                <AppHeader active="dashboard" />

                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-8 space-y-6">
                    <div className="bg-white rounded-xl border border-slate-200 p-6">
                        <h1 className="text-xl font-semibold text-slate-900">
                            Selamat datang, {user?.name ?? 'Pengguna'}
                        </h1>
                        <p className="mt-1 text-sm text-slate-500">
                            EPMS PT YoungHyun Star berjalan di engine Laravel for Rust v
                            {laravelVersion}.
                        </p>

                        <div className="mt-5 grid grid-cols-1 sm:grid-cols-3 gap-4">
                            <div className="rounded-lg border border-slate-200 bg-slate-50/70 p-4">
                                <p className="text-xs font-medium uppercase tracking-wider text-slate-500">
                                    Peran Aktif
                                </p>
                                <p className="mt-1.5 text-sm font-semibold text-slate-900">
                                    {roles.length > 0 ? roles.join(', ') : 'Tanpa peran'}
                                </p>
                            </div>

                            <div className="rounded-lg border border-slate-200 bg-slate-50/70 p-4">
                                <p className="text-xs font-medium uppercase tracking-wider text-slate-500">
                                    Hak Akses Efektif
                                </p>
                                <p className="mt-1.5 text-2xl font-semibold font-mono text-slate-900 tabular-nums">
                                    {permissionsCount}
                                </p>
                            </div>

                            <div className="rounded-lg border border-emerald-200 bg-emerald-50/60 p-4">
                                <p className="text-xs font-medium uppercase tracking-wider text-emerald-700">
                                    Status Migrasi
                                </p>
                                <p className="mt-1.5 text-sm font-semibold text-emerald-900">
                                    Wave 1–4 Aktif · HRD, Organisasi, KPI, Tata Kelola &amp; 5 Modul Operasional
                                </p>
                            </div>
                        </div>

                        {modules.length > 0 && (
                            <div className="mt-6 pt-5 border-t border-slate-200 grid grid-cols-1 md:grid-cols-2 gap-4">
                                {modules.map((m) => (
                                    <Link
                                        key={m.href}
                                        href={m.href}
                                        className="rounded-xl border border-slate-200 p-4 hover:border-indigo-400 hover:bg-indigo-50/30 transition-colors flex flex-col justify-between gap-2"
                                    >
                                        <div>
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="text-sm font-semibold text-slate-900">
                                                    {m.title}
                                                </p>
                                                <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600">
                                                    {m.badge}
                                                </span>
                                            </div>
                                            <p className="mt-1 text-xs text-slate-500">{m.desc}</p>
                                        </div>
                                        <span className="text-xs font-semibold text-indigo-600">
                                            Buka Modul →
                                        </span>
                                    </Link>
                                ))}
                            </div>
                        )}
                    </div>
                </main>
            </div>
        </>
    );
}
