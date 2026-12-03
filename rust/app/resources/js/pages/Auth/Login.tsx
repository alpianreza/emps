import { Form, Head } from '@inertiajs/react';

export default function Login() {
    return (
        <>
            <Head title="Masuk — EPMS | PT YoungHyun Star" />
            <div className="min-h-screen flex flex-col justify-center px-4 py-12 bg-slate-50">
                <div className="mx-auto w-full max-w-[400px]">
                    <div className="text-center mb-7">
                        <img
                            src="/images/logo-yhs-full.png"
                            alt="PT YoungHyun Star"
                            className="h-11 w-auto mx-auto object-contain"
                        />
                        <p className="mt-3 text-xs font-medium tracking-wide text-slate-500">
                            EPMS · PT YoungHyun Star (Laravel Rust)
                        </p>
                    </div>

                    <div className="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-7">
                        <div className="mb-6">
                            <h1 className="text-lg font-semibold text-slate-900">Masuk ke Sistem</h1>
                            <p className="mt-1 text-xs text-slate-500">
                                Gunakan <strong>NIK Karyawan</strong> (
                                <span className="font-mono text-slate-700">YHS12345</span>) atau email{' '}
                                <span className="font-mono text-slate-700">@ptyhs.com</span>
                            </p>
                        </div>

                        <Form action="/login" method="post" className="space-y-4">
                            {({ errors, processing }) => (
                                <>
                                    <div>
                                        <label
                                            htmlFor="login"
                                            className="block text-xs font-medium text-slate-700 mb-1.5"
                                        >
                                            NIK Karyawan atau Email
                                        </label>
                                        <input
                                            id="login"
                                            name="login"
                                            type="text"
                                            required
                                            autoFocus
                                            autoComplete="username"
                                            placeholder="YHS12345"
                                            className="block w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900/10"
                                        />
                                        {errors.login && (
                                            <p className="mt-1.5 text-xs text-red-600">{errors.login}</p>
                                        )}
                                    </div>

                                    <div>
                                        <label
                                            htmlFor="password"
                                            className="block text-xs font-medium text-slate-700 mb-1.5"
                                        >
                                            Kata Sandi
                                        </label>
                                        <input
                                            id="password"
                                            name="password"
                                            type="password"
                                            required
                                            autoComplete="current-password"
                                            placeholder="••••••••"
                                            className="block w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900/10"
                                        />
                                        {errors.password && (
                                            <p className="mt-1.5 text-xs text-red-600">{errors.password}</p>
                                        )}
                                    </div>

                                    <label className="inline-flex items-center gap-2 text-xs text-slate-600 cursor-pointer pt-0.5">
                                        <input
                                            type="checkbox"
                                            name="remember"
                                            value="1"
                                            className="rounded border-slate-300 text-slate-900 focus:ring-slate-900"
                                        />
                                        <span>Ingat sesi saya</span>
                                    </label>

                                    <button
                                        type="submit"
                                        disabled={processing}
                                        className="w-full inline-flex items-center justify-center gap-2 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-medium text-white hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-slate-900/20 transition cursor-pointer disabled:opacity-50"
                                    >
                                        <span>{processing ? 'Memproses...' : 'Masuk'}</span>
                                    </button>
                                </>
                            )}
                        </Form>
                    </div>

                    <p className="mt-5 text-center text-xs text-slate-400">
                        Lupa kata sandi? Hubungi HRD PT YoungHyun Star.
                    </p>
                </div>
            </div>
        </>
    );
}
