<!DOCTYPE html>
<html lang="id" class="h-full bg-slate-50">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" type="image/png" href="{{ asset('images/logo-yhs-icon.png') }}">
    <title>Masuk — EPMS | PT YoungHyun Star</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full font-sans antialiased text-slate-900 bg-slate-50 flex flex-col justify-center px-4 py-12">
    <div class="mx-auto w-full max-w-[400px]">
        <!-- Brand Logo -->
        <div class="text-center mb-7">
            <img
                src="{{ asset('images/logo-yhs-full.png') }}"
                alt="PT YoungHyun Star"
                class="h-11 w-auto mx-auto object-contain"
            >
            <p class="mt-3 text-xs font-medium tracking-wide text-slate-500">
                EPMS · PT YoungHyun Star
            </p>
        </div>

        <!-- Clean Minimal Login Card -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-7">
            <div class="mb-6">
                <h1 class="text-lg font-semibold text-slate-900">Masuk ke Sistem</h1>
                <p class="mt-1 text-xs text-slate-500">
                    Gunakan <strong>NIK</strong> (<span class="font-mono text-slate-700">YHS12345</span>) atau email <span class="font-mono text-slate-700">@ptyhs.com</span>
                </p>
            </div>

            @if ($errors->any())
                <div class="mb-5 rounded-lg border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs text-red-700 flex items-start gap-2">
                    <x-lucide-alert-circle class="w-4 h-4 mt-0.5 shrink-0" />
                    <div>
                        @foreach ($errors->unique() as $error)
                            <p>{{ $error }}</p>
                        @endforeach
                    </div>
                </div>
            @endif

            <form method="POST" action="{{ route('login.store') }}" class="space-y-4">
                @csrf

                <div>
                    <label for="login" class="block text-xs font-medium text-slate-700 mb-1.5">
                        NIK atau Email
                    </label>
                    <input
                        id="login"
                        name="login"
                        type="text"
                        value="{{ old('login') }}"
                        required
                        autofocus
                        autocomplete="username"
                        placeholder="YHS12345"
                        class="block w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900/10"
                    >
                </div>

                <div>
                    <label for="password" class="block text-xs font-medium text-slate-700 mb-1.5">
                        Kata Sandi
                    </label>
                    <input
                        id="password"
                        name="password"
                        type="password"
                        required
                        autocomplete="current-password"
                        placeholder="••••••••"
                        class="block w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900/10"
                    >
                </div>

                <label class="inline-flex items-center gap-2 text-xs text-slate-600 cursor-pointer pt-0.5">
                    <input
                        type="checkbox"
                        name="remember"
                        value="1"
                        class="rounded border-slate-300 text-slate-900 focus:ring-slate-900"
                    >
                    <span>Ingat sesi saya</span>
                </label>

                <button
                    type="submit"
                    class="w-full inline-flex items-center justify-center gap-2 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-medium text-white hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-slate-900/20 transition cursor-pointer"
                >
                    <span>Masuk</span>
                </button>
            </form>
        </div>

        <p class="mt-5 text-center text-xs text-slate-400">
            Lupa kata sandi? Hubungi HRD PT YoungHyun Star.
        </p>
    </div>
</body>
</html>
