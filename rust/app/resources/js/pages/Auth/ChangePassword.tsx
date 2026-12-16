import { Head, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

import AppHeader, { SharedUser } from '../../components/AppHeader';

interface PageProps {
    auth: { user: (SharedUser & { must_change_password?: boolean }) | null };
    flash?: { toast?: string };
    errors: Record<string, string>;
    [key: string]: unknown;
}

export default function ChangePassword() {
    const page = usePage<PageProps>();
    const { auth, errors } = page.props;
    const flash = (page.flash ?? page.props.flash ?? {}) as { toast?: string };
    const [currentPassword, setCurrentPassword] = useState('');
    const [newPassword, setNewPassword] = useState('');
    const [confirmPassword, setConfirmPassword] = useState('');
    const [busy, setBusy] = useState(false);

    function submit(e: FormEvent) {
        e.preventDefault();
        setBusy(true);
        router.post(
            '/change-password',
            {
                current_password: currentPassword,
                new_password: newPassword,
                new_password_confirmation: confirmPassword,
            },
            {
                onSuccess: () => {
                    setCurrentPassword('');
                    setNewPassword('');
                    setConfirmPassword('');
                },
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Ubah Kata Sandi — EPMS" />
            <AppHeader active="password" />

            <main className="max-w-xl mx-auto px-4 sm:px-6 py-8 space-y-6">
                {auth.user?.must_change_password && (
                    <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        Untuk keamanan akun Anda, harap segera ganti kata sandi sementara dengan kata
                        sandi pribadi baru (minimal 8 karakter).
                    </div>
                )}

                {flash?.toast && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">
                        {flash.toast}
                    </div>
                )}

                <section className="bg-white rounded-xl border border-slate-200 shadow-xs p-6 space-y-5">
                    <div>
                        <h1 className="text-lg font-semibold text-slate-900">Ubah Kata Sandi</h1>
                        <p className="text-xs text-slate-500 mt-1">
                            Perbarui kata sandi akun login Anda ({auth.user?.username ?? auth.user?.email}).
                        </p>
                    </div>

                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label className="block text-xs font-medium text-slate-700 mb-1">
                                Kata Sandi Saat Ini
                            </label>
                            <input
                                type="password"
                                value={currentPassword}
                                onChange={(e) => setCurrentPassword(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                                required
                            />
                            {errors.current_password && (
                                <p className="text-xs text-red-600 mt-1">{errors.current_password}</p>
                            )}
                        </div>

                        <div>
                            <label className="block text-xs font-medium text-slate-700 mb-1">
                                Kata Sandi Baru (min. 8 karakter)
                            </label>
                            <input
                                type="password"
                                value={newPassword}
                                onChange={(e) => setNewPassword(e.target.value)}
                                minLength={8}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                                required
                            />
                            {errors.new_password && (
                                <p className="text-xs text-red-600 mt-1">{errors.new_password}</p>
                            )}
                        </div>

                        <div>
                            <label className="block text-xs font-medium text-slate-700 mb-1">
                                Konfirmasi Kata Sandi Baru
                            </label>
                            <input
                                type="password"
                                value={confirmPassword}
                                onChange={(e) => setConfirmPassword(e.target.value)}
                                minLength={8}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none"
                                required
                            />
                            {errors.new_password_confirmation && (
                                <p className="text-xs text-red-600 mt-1">
                                    {errors.new_password_confirmation}
                                </p>
                            )}
                        </div>

                        <button
                            type="submit"
                            disabled={busy}
                            className="w-full rounded-lg bg-slate-900 text-white px-4 py-2 text-sm font-medium hover:bg-slate-800 disabled:opacity-50 cursor-pointer"
                        >
                            {busy ? 'Menyimpan...' : 'Simpan Kata Sandi Baru'}
                        </button>
                    </form>
                </section>
            </main>
        </div>
    );
}
