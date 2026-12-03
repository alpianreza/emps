import { Form, Head, Link, usePage } from '@inertiajs/react';

interface SharedUser {
    id: number;
    name: string;
    email: string | null;
    username: string | null;
    roles: string[];
    permissions: string[];
}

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

    return (
        <>
            <Head title="Dashboard — EPMS | PT YoungHyun Star" />
            <div className="min-h-screen bg-slate-50">
                <header className="bg-white border-b border-slate-200">
                    <div className="max-w-6xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
                        <div className="flex items-center gap-3">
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
                                    Laravel for Rust v{laravelVersion}
                                </p>
                            </div>
                        </div>

                        <div className="flex items-center gap-4">
                            {user && (
                                <div className="text-right hidden sm:block">
                                    <p className="text-xs font-semibold text-slate-900">{user.name}</p>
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

                <main className="max-w-6xl mx-auto px-4 sm:px-6 py-8 space-y-6">
                    <div className="bg-white rounded-xl border border-slate-200 p-6">
                        <h1 className="text-xl font-semibold text-slate-900">
                            Selamat datang, {user?.name ?? 'Pengguna'}
                        </h1>
                        <p className="mt-1 text-sm text-slate-500">
                            Autentikasi, pembacaan peran RBAC Spatie, dan audit log sudah aktif di engine
                            Laravel Rust.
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
                                    Wave 1 Aktif · Auth, Impor Log &amp; Penilaian HRD
                                </p>
                            </div>
                        </div>

                        {(roles.includes('Super Admin') ||
                            user?.permissions.includes('hrd.view')) && (
                            <div className="mt-6 pt-5 border-t border-slate-200 flex items-center justify-between gap-4">
                                <div>
                                    <p className="text-sm font-semibold text-slate-900">
                                        Modul Penilaian HRD (Data-Driven)
                                    </p>
                                    <p className="text-xs text-slate-500">
                                        Skor 7-indikator otomatis, impor log mesin fingerprint CSV,
                                        dan rekonsiliasi Dry-Run rekap absen harian (.xlsx).
                                    </p>
                                </div>
                                <Link
                                    href="/hrd"
                                    className="shrink-0 rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700"
                                >
                                    Buka Penilaian HRD →
                                </Link>
                            </div>
                        )}
                    </div>
                </main>
            </div>
        </>
    );
}
