<!DOCTYPE html>
<html lang="id" class="bg-slate-50">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" type="image/png" href="{{ asset('images/logo-yhs-icon.png') }}">
    <title>{{ isset($title) ? $title.' — EPMS | PT YoungHyun Star' : 'EPMS — PT YoungHyun Star' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="min-h-screen font-sans antialiased text-slate-900 bg-slate-50" x-data="{ sidebarOpen: false }">
    @php
        $authUser = auth()->user();
        $companyName = \App\Modules\Governance\Models\SystemSetting::getValue('company_name', 'PT YoungHyun Star');
    @endphp

    <div class="min-h-screen flex">
        <!-- Mobile Sidebar Backdrop -->
        <div
            x-show="sidebarOpen"
            x-cloak
            x-transition.opacity
            @click="sidebarOpen = false"
            class="fixed inset-0 z-40 bg-slate-900/50 lg:hidden"
        ></div>

        <!-- Sidebar Navigation -->
        <aside
            :class="sidebarOpen ? 'translate-x-0' : 'max-lg:-translate-x-full'"
            class="fixed inset-y-0 left-0 z-50 w-64 bg-white border-r border-slate-200/90 flex flex-col transition-transform duration-200 ease-in-out lg:sticky lg:top-0 lg:h-screen lg:shrink-0"
        >
            <!-- Brand Header -->
            <div class="h-16 px-4 flex items-center justify-between border-b border-slate-100 shrink-0">
                <a href="{{ route('home') }}" class="flex items-center gap-3 min-w-0">
                    <div class="h-9 w-9 rounded-xl bg-slate-50 border border-slate-200/80 flex items-center justify-center p-1.5 shrink-0">
                        <img src="{{ asset('images/logo-yhs-icon.png') }}" alt="YHS" class="h-full w-full object-contain">
                    </div>
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-slate-900 tracking-tight truncate">EPMS</p>
                        <p class="text-[11px] text-slate-500 truncate">{{ $companyName }}</p>
                    </div>
                </a>
                <button
                    type="button"
                    @click="sidebarOpen = false"
                    class="lg:hidden p-1.5 rounded-md text-slate-500 hover:bg-slate-100"
                    aria-label="Tutup menu"
                >
                    <x-lucide-x class="w-4 h-4" />
                </button>
            </div>

            <!-- Navigation Links -->
            <nav class="flex-1 overflow-y-auto px-3 py-4 space-y-6">
                @if (! $authUser->isSelfServiceOnly())
                    <div>
                        <p class="px-2.5 mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                            Ringkasan
                        </p>
                        <div class="space-y-0.5">
                            <a
                                href="{{ route('dashboard') }}"
                                class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('dashboard') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                            >
                                <x-lucide-layout-dashboard class="w-4 h-4 shrink-0" />
                                <span>Dashboard</span>
                            </a>
                        </div>
                    </div>
                @endif

                <div>
                    <p class="px-2.5 mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                        Manajemen SDM
                    </p>
                    <div class="space-y-0.5">
                        @can('employees.view-any')
                            <a
                                href="{{ route('employees.index') }}"
                                class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('employees.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                            >
                                <x-lucide-users class="w-4 h-4 shrink-0" />
                                <span>Master Karyawan</span>
                            </a>
                        @endcan

                        @can('movements.view-any')
                            <a
                                href="{{ route('employment-history.index') }}"
                                class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('employment-history.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                            >
                                <x-lucide-git-branch class="w-4 h-4 shrink-0" />
                                <span>Riwayat Mutasi</span>
                            </a>
                        @endcan

                        @if ($authUser->employee_id)
                            <a
                                href="{{ route('my-profile') }}"
                                class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('my-profile') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                            >
                                <x-lucide-id-card class="w-4 h-4 shrink-0" />
                                <span>Profil &amp; Histori Saya</span>
                            </a>
                        @endif
                    </div>
                </div>

                @if ($authUser->can('organization.view') || $authUser->can('kpi.view'))
                    <div>
                        <p class="px-2.5 mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                            Organisasi &amp; KPI
                        </p>
                        <div class="space-y-0.5">
                            @can('organization.view')
                                <a
                                    href="{{ route('organization.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('organization.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-building-2 class="w-4 h-4 shrink-0" />
                                    <span>Struktur Organisasi</span>
                                </a>
                            @endcan

                            @can('kpi.view')
                                <a
                                    href="{{ route('kpi.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('kpi.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-sliders-horizontal class="w-4 h-4 shrink-0" />
                                    <span>Konfigurasi KPI</span>
                                </a>
                            @endcan
                        </div>
                    </div>
                @endif

                @if ($authUser->can('hrd.view') || $authUser->can('production.view') || $authUser->can('qc.view') || $authUser->can('ie.view') || $authUser->can('hse.view') || $authUser->can('five-s.view'))
                    <div>
                        <p class="px-2.5 mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                            Penilaian Operasional
                        </p>
                        <div class="space-y-0.5">
                            @can('hrd.view')
                                <a
                                    href="{{ route('hrd.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('hrd.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-clipboard-check class="w-4 h-4 shrink-0" />
                                    <span>Penilaian HRD</span>
                                </a>
                            @endcan

                            @can('production.view')
                                <a
                                    href="{{ route('production.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('production.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-factory class="w-4 h-4 shrink-0" />
                                    <span>Penilaian Produksi</span>
                                </a>
                            @endcan

                            @can('qc.view')
                                <a
                                    href="{{ route('qc.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('qc.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-microscope class="w-4 h-4 shrink-0" />
                                    <span>Penilaian QC</span>
                                </a>
                            @endcan

                            @can('ie.view')
                                <a
                                    href="{{ route('ie.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('ie.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-layers class="w-4 h-4 shrink-0" />
                                    <span>IE &amp; Skill Matrix</span>
                                </a>
                            @endcan

                            @can('hse.view')
                                <a
                                    href="{{ route('hse.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('hse.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-hard-hat class="w-4 h-4 shrink-0" />
                                    <span>Penilaian K3 / HSE</span>
                                </a>
                            @endcan

                            @can('five-s.view')
                                <a
                                    href="{{ route('five-s.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('five-s.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-sparkles class="w-4 h-4 shrink-0" />
                                    <span>Audit 5R</span>
                                </a>
                            @endcan
                        </div>
                    </div>
                @endif

                @if ($authUser->can('scoring.view') || $authUser->can('kartap.view') || $authUser->can('ranking.view') || $authUser->can('reports.view'))
                    <div>
                        <p class="px-2.5 mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                            Evaluasi &amp; Keputusan
                        </p>
                        <div class="space-y-0.5">
                            @can('scoring.view')
                                <a
                                    href="{{ route('scoring.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('scoring.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-calculator class="w-4 h-4 shrink-0" />
                                    <span>Mesin Skor Otomatis</span>
                                </a>
                                <a
                                    href="{{ route('historical.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('historical.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-trending-up class="w-4 h-4 shrink-0" />
                                    <span>Histori Performa</span>
                                </a>
                            @endcan

                            @can('kartap.view')
                                <a
                                    href="{{ route('permanent-recommendations.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('permanent-recommendations.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-award class="w-4 h-4 shrink-0" />
                                    <span>Pengangkatan Tetap (PKWTT)</span>
                                </a>
                            @endcan

                            @can('ranking.view')
                                <a
                                    href="{{ route('ranking.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('ranking.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-trophy class="w-4 h-4 shrink-0" />
                                    <span>Peringkat Karyawan</span>
                                </a>
                            @endcan

                            @can('reports.view')
                                <a
                                    href="{{ route('reports.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('reports.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-file-spreadsheet class="w-4 h-4 shrink-0" />
                                    <span>Pusat Laporan PDF/Excel</span>
                                </a>
                            @endcan
                        </div>
                    </div>
                @endif

                @if ($authUser->can('corrections.submit') || $authUser->can('corrections.view-any') || $authUser->can('anomalies.view') || $authUser->can('audit-logs.view') || $authUser->can('settings.manage'))
                    <div>
                        <p class="px-2.5 mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                            Tata Kelola &amp; Integritas
                        </p>
                        <div class="space-y-0.5">
                            @if ($authUser->can('corrections.submit') || $authUser->can('corrections.view-any') || $authUser->can('corrections.approve'))
                                <a
                                    href="{{ route('corrections.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('corrections.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-file-pen-line class="w-4 h-4 shrink-0" />
                                    <span>Koreksi &amp; Persetujuan</span>
                                </a>
                            @endif

                            @can('anomalies.view')
                                <a
                                    href="{{ route('anomalies.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('anomalies.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-shield-alert class="w-4 h-4 shrink-0" />
                                    <span>Integritas &amp; Anomali</span>
                                </a>
                            @endcan

                            @can('audit-logs.view')
                                <a
                                    href="{{ route('audit-logs.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('audit-logs.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-shield-check class="w-4 h-4 shrink-0" />
                                    <span>Jejak Audit</span>
                                </a>
                            @endcan

                            @can('settings.manage')
                                <a
                                    href="{{ route('settings.index') }}"
                                    class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-sm font-medium transition {{ request()->routeIs('settings.*') ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900' }}"
                                >
                                    <x-lucide-settings class="w-4 h-4 shrink-0" />
                                    <span>Pengaturan Sistem</span>
                                </a>
                            @endcan
                        </div>
                    </div>
                @endif
            </nav>

            <!-- Sidebar Footer -->
            <div class="p-3 border-t border-slate-200 bg-slate-50/70 shrink-0">
                <div class="flex items-center gap-2.5 px-2 py-1.5">
                    <div class="h-8 w-8 rounded-full bg-slate-200 text-slate-700 flex items-center justify-center text-xs font-semibold shrink-0">
                        {{ strtoupper(substr($authUser->name, 0, 2)) }}
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="text-xs font-semibold text-slate-900 truncate">{{ $authUser->name }}</p>
                        <p class="text-[11px] text-slate-500 truncate">{{ $authUser->primaryRoleName() }}</p>
                    </div>
                </div>
            </div>
        </aside>

        <!-- Main Column -->
        <div class="flex-1 flex flex-col min-w-0">
            <!-- Top Navigation Bar -->
            <header class="h-16 bg-white border-b border-slate-200 px-4 sm:px-6 lg:px-8 flex items-center justify-between gap-4 sticky top-0 z-30">
                <div class="flex items-center gap-3 min-w-0">
                    <button
                        type="button"
                        @click="sidebarOpen = true"
                        class="lg:hidden p-2 rounded-lg text-slate-600 hover:bg-slate-100"
                        aria-label="Buka menu"
                    >
                        <x-lucide-menu class="w-5 h-5" />
                    </button>

                    <!-- Breadcrumbs -->
                    <nav class="flex items-center text-sm text-slate-500 min-w-0" aria-label="Breadcrumb">
                        <a href="{{ route('home') }}" class="hover:text-slate-900 transition shrink-0">EPMS</a>
                        @if (isset($breadcrumbs) && is_array($breadcrumbs))
                            @foreach ($breadcrumbs as $crumb)
                                <x-lucide-chevron-right class="w-4 h-4 mx-1.5 text-slate-400 shrink-0" />
                                @if (! empty($crumb['url']))
                                    <a href="{{ $crumb['url'] }}" class="hover:text-slate-900 transition truncate">{{ $crumb['label'] }}</a>
                                @else
                                    <span class="font-medium text-slate-900 truncate">{{ $crumb['label'] }}</span>
                                @endif
                            @endforeach
                        @elseif (isset($title))
                            <x-lucide-chevron-right class="w-4 h-4 mx-1.5 text-slate-400 shrink-0" />
                            <span class="font-medium text-slate-900 truncate">{{ $title }}</span>
                        @endif
                    </nav>
                </div>

                <div class="flex items-center gap-2.5 shrink-0">
                    <span class="hidden sm:inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700 ring-1 ring-inset ring-slate-200">
                        <x-lucide-shield class="w-3.5 h-3.5 text-slate-500" />
                        {{ $authUser->primaryRoleName() }}
                    </span>

                    <a
                        href="{{ route('password.change') }}"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition"
                        title="Ubah Kata Sandi"
                    >
                        <x-lucide-key-round class="w-3.5 h-3.5" />
                        <span class="hidden md:inline">Sandi</span>
                    </a>

                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button
                            type="submit"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 hover:text-slate-900 transition cursor-pointer"
                        >
                            <x-lucide-log-out class="w-3.5 h-3.5" />
                            <span>Keluar</span>
                        </button>
                    </form>
                </div>
            </header>

            @if ($authUser->must_change_password && ! request()->routeIs('password.change'))
                <div class="bg-amber-50 border-b border-amber-200 px-4 sm:px-6 lg:px-8 py-2.5 flex items-center justify-between gap-4 text-xs text-amber-900">
                    <span class="flex items-center gap-2">
                        <x-lucide-key-round class="w-4 h-4 text-amber-600 shrink-0" />
                        <span>Anda sedang menggunakan kata sandi sementara dari HRD. Demi keamanan, mohon segera ubah kata sandi Anda.</span>
                    </span>
                    <a href="{{ route('password.change') }}" class="font-semibold text-amber-900 underline whitespace-nowrap">Ubah Sekarang →</a>
                </div>
            @endif

            <!-- Livewire Toast Notification -->
            <div
                x-data="{ show: false, type: 'success', message: '', timer: null }"
                x-on:toast.window="
                    type = $event.detail.type || 'success';
                    message = $event.detail.message || '';
                    show = true;
                    clearTimeout(timer);
                    timer = setTimeout(() => show = false, 4500);
                "
                x-show="show"
                x-cloak
                x-transition
                class="fixed bottom-5 right-5 z-50 max-w-md"
            >
                <div
                    :class="type === 'error'
                        ? 'bg-red-50 border-red-200 text-red-800'
                        : 'bg-slate-900 border-slate-800 text-white'"
                    class="rounded-xl border shadow-lg px-4 py-3 text-sm flex items-center gap-3"
                >
                    <span class="font-medium" x-text="message"></span>
                    <button type="button" @click="show = false" class="opacity-70 hover:opacity-100 text-xs ml-2 cursor-pointer">Tutup</button>
                </div>
            </div>

            <!-- Main Content Area -->
            <main class="flex-1 p-4 sm:p-6 lg:p-8 max-w-[1440px] w-full mx-auto">
                {{ $slot }}
            </main>
        </div>
    </div>

    @livewireScripts
    @stack('scripts')
</body>
</html>
