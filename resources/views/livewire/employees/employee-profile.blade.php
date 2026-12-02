<div class="space-y-6">
    @if (! $employee)
        <div class="bg-white rounded-xl border border-slate-200 p-10 text-center max-w-xl mx-auto">
            <div class="mx-auto h-12 w-12 rounded-full bg-slate-100 text-slate-500 flex items-center justify-center">
                <x-lucide-user-x class="w-6 h-6" />
            </div>
            <h2 class="mt-4 text-base font-semibold text-slate-900">Akun Belum Terhubung ke Data Karyawan</h2>
            <p class="mt-1 text-sm text-slate-500">
                Akun login Anda belum dikaitkan dengan nomor induk karyawan pada Master Karyawan. Hubungi HRD Admin untuk menautkan akun.
            </p>
        </div>
    @else
        <!-- Employee Profile Header Card -->
        <div class="bg-white rounded-xl border border-slate-200 p-6">
            <div class="flex flex-col gap-5">
                <div class="flex items-start sm:items-center gap-4 min-w-0">
                    @if ($employee->photoUrl())
                        <img src="{{ $employee->photoUrl() }}" alt="{{ $employee->full_name }}" class="h-16 w-16 rounded-xl object-cover ring-1 ring-slate-200 shrink-0">
                    @else
                        <div class="h-16 w-16 rounded-xl bg-slate-900 text-white font-semibold text-lg flex items-center justify-center shrink-0">
                            {{ $employee->initials() }}
                        </div>
                    @endif

                    <div class="min-w-0">
                        <div class="flex items-center gap-2.5 flex-wrap">
                            <h1 class="text-xl font-semibold text-slate-900">{{ $employee->full_name }}</h1>
                            <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset {{ $employee->employment_status->badgeClasses() }}">
                                {{ $employee->employment_status->label() }}
                            </span>
                            <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset {{ $employee->employment_type->badgeClasses() }}">
                                {{ $employee->employment_type->label() }}
                            </span>
                        </div>
                        <p class="mt-1 text-sm text-slate-600">
                            {{ $employee->position->name }} · {{ $employee->department->name }}
                        </p>
                        <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-500">
                            <span class="font-mono">NIK: {{ $employee->employee_code }}</span>
                            <span class="font-mono">No. KTP: {{ $employee->nik }}</span>
                            <span>Masa Kerja: <strong class="text-slate-700">{{ $employee->tenureDescription() }}</strong></span>
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 pt-3 border-t border-slate-100">
                    <a
                        href="{{ route('reports.employee-dossier.pdf', ['employee' => $employee->id, 'period_id' => $selectedPeriodId ?: null]) }}"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-medium text-emerald-800 hover:bg-emerald-100 transition"
                    >
                        <x-lucide-file-down class="w-3.5 h-3.5" />
                        <span>Unduh Dossier PDF</span>
                    </a>
                    @can('employees.update')
                        <button
                            type="button"
                            wire:click="openCredentialsModal"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer"
                        >
                            <x-lucide-mail-plus class="w-3.5 h-3.5" />
                            <span>Kirim Akses &amp; Password</span>
                        </button>
                    @endcan
                    @can('movements.create')
                        <button
                            type="button"
                            wire:click="openMovementModal"
                            class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer"
                        >
                            <x-lucide-git-branch class="w-3.5 h-3.5" />
                            <span>Catat Mutasi / Jabatan</span>
                        </button>
                    @endcan
                    @can('contracts.manage')
                        <button
                            type="button"
                            wire:click="openContractModal"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            <x-lucide-file-plus-2 class="w-3.5 h-3.5" />
                            <span>Tambah Kontrak</span>
                        </button>
                    @endcan
                    @can('documents.manage')
                        <button
                            type="button"
                            wire:click="openDocumentModal"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            <x-lucide-upload class="w-3.5 h-3.5" />
                            <span>Unggah Dokumen</span>
                        </button>
                    @endcan
                </div>
            </div>

            <!-- Tabs Navigation -->
            <div class="mt-6 pt-4 border-t border-slate-100 flex items-center gap-2 overflow-x-auto">
                @php
                    $tabs = [
                        'info' => ['label' => 'Informasi Karyawan', 'icon' => 'user'],
                        'movements' => ['label' => 'Histori Jabatan ('.$employee->movements->count().')', 'icon' => 'git-branch'],
                        'contracts' => ['label' => 'Kontrak Kerja ('.$employee->contracts->count().')', 'icon' => 'file-text'],
                        'documents' => ['label' => 'Dokumen ('.$employee->documents->count().')', 'icon' => 'folder-open'],
                        'performance' => ['label' => 'Performa & Pengangkatan', 'icon' => 'bar-chart-3'],
                    ];
                @endphp
                @foreach ($tabs as $key => $tab)
                    <button
                        type="button"
                        wire:click="setTab('{{ $key }}')"
                        class="inline-flex items-center gap-1.5 rounded-lg px-3.5 py-2 text-xs font-medium whitespace-nowrap transition cursor-pointer {{ $activeTab === $key ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}"
                    >
                        <span>{{ $tab['label'] }}</span>
                    </button>
                @endforeach
            </div>
        </div>

        <!-- TAB 1: Employee Information -->
        @if ($activeTab === 'info')
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div class="lg:col-span-2 bg-white rounded-xl border border-slate-200 p-6">
                    <h2 class="text-sm font-semibold text-slate-900 pb-3 border-b border-slate-100">Data Pokok &amp; Penempatan Saat Ini</h2>
                    <dl class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-4 text-sm">
                        <div>
                            <dt class="text-xs text-slate-500">ID Karyawan</dt>
                            <dd class="mt-0.5 font-mono font-medium text-slate-900">{{ $employee->employee_code }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-slate-500">NIK (Nomor Induk Kependudukan)</dt>
                            <dd class="mt-0.5 font-mono font-medium text-slate-900">{{ $employee->nik }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-slate-500">Jenis Kelamin</dt>
                            <dd class="mt-0.5 font-medium text-slate-900">{{ $employee->gender === 'L' ? 'Laki-laki' : 'Perempuan' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-slate-500">Tanggal Bergabung</dt>
                            <dd class="mt-0.5 font-medium text-slate-900 tabular-nums">{{ $employee->join_date->format('d F Y') }} ({{ $employee->tenureDescription() }})</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-slate-500">Departemen</dt>
                            <dd class="mt-0.5 font-medium text-slate-900">{{ $employee->department->name }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-slate-500">Jabatan &amp; Keluarga KPI</dt>
                            <dd class="mt-0.5 font-medium text-slate-900">{{ $employee->position->name }} <span class="text-xs font-mono text-slate-500">({{ $employee->position->job_family }})</span></dd>
                        </div>
                        <div class="sm:col-span-2">
                            <dt class="text-xs text-slate-500">Periode Kontrak Aktif</dt>
                            <dd class="mt-0.5 font-medium text-slate-900 tabular-nums">
                                {{ $employee->contract_start?->format('d M Y') ?? '-' }}
                                s/d
                                {{ $employee->contract_end?->format('d M Y') ?? 'Tidak Berjangka (PKWTT)' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-slate-500">Email</dt>
                            <dd class="mt-0.5 text-slate-800">{{ $employee->email ?? '-' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-slate-500">Telepon</dt>
                            <dd class="mt-0.5 text-slate-800 font-mono">{{ $employee->phone ?? '-' }}</dd>
                        </div>
                        <div class="sm:col-span-2">
                            <dt class="text-xs text-slate-500">Catatan SDM</dt>
                            <dd class="mt-0.5 text-slate-700">{{ $employee->notes ?: '-' }}</dd>
                        </div>
                    </dl>
                </div>

                <div class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900 pb-3 border-b border-slate-100">Struktur Pelaporan</h2>
                        <div class="mt-3">
                            <p class="text-xs text-slate-500">Atasan Langsung</p>
                            @if ($employee->supervisor)
                                <div class="mt-1.5 rounded-lg border border-slate-200 bg-slate-50 p-3">
                                    <p class="text-sm font-medium text-slate-900">{{ $employee->supervisor->full_name }}</p>
                                    <p class="text-xs text-slate-500">{{ $employee->supervisor->position?->name }} · {{ $employee->supervisor->employee_code }}</p>
                                </div>
                            @else
                                <p class="mt-1 text-xs text-slate-400 italic">Tidak memiliki atasan langsung terdaftar</p>
                            @endif
                        </div>
                    </div>

                    <div>
                        <p class="text-xs text-slate-500">Bawahan Langsung ({{ $employee->subordinates->count() }})</p>
                        @if ($employee->subordinates->isNotEmpty())
                            <ul class="mt-2 divide-y divide-slate-100 border border-slate-200 rounded-lg overflow-hidden">
                                @foreach ($employee->subordinates->take(6) as $sub)
                                    <li class="px-3 py-2 text-xs flex items-center justify-between bg-white">
                                        <span class="font-medium text-slate-800">{{ $sub->full_name }}</span>
                                        <span class="text-slate-500">{{ $sub->position?->name }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="mt-1 text-xs text-slate-400">Tidak ada bawahan langsung.</p>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        <!-- TAB 2: Immutable Employment History -->
        @if ($activeTab === 'movements')
            <div class="space-y-4">
                <!-- Historical KPI Position Resolver Widget -->
                <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div>
                        <h3 class="text-sm font-semibold text-slate-900">Verifikasi Penugasan &amp; Keluarga KPI Historis</h3>
                        <p class="text-xs text-slate-500 mt-0.5">
                            Uji tanggal mana pun selama masa kerja untuk melihat jabatan tepat yang menjadi acuan Mesin Skor pada periode tersebut.
                        </p>
                    </div>
                    <div class="flex items-center gap-3">
                        <input
                            type="date"
                            wire:model.live="lookupDate"
                            class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm bg-white"
                        >
                        @if ($historicalAssignment)
                            <div class="rounded-lg bg-emerald-50 border border-emerald-200 px-3.5 py-2 text-xs">
                                <p class="font-semibold text-emerald-900">{{ $historicalAssignment->toPosition->name }}</p>
                                <p class="text-emerald-700">
                                    {{ $historicalAssignment->toDepartment->name }}{{ $historicalAssignment->toSection ? ' / '.$historicalAssignment->toSection->name : '' }}
                                    · KPI: <span class="font-mono">{{ $historicalAssignment->toPosition->job_family }}</span>
                                </p>
                            </div>
                        @else
                            <div class="rounded-lg bg-slate-100 px-3.5 py-2 text-xs text-slate-500">
                                Belum terdaftar pada tanggal tersebut
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Timeline -->
                <div class="bg-white rounded-xl border border-slate-200 p-6">
                    <div class="flex items-center justify-between pb-4 border-b border-slate-100">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-900">Linimasa Histori Jabatan (Immutable)</h2>
                            <p class="text-xs text-slate-500">Histori terdahulu tidak pernah dihapus ketika karyawan berpindah departemen.</p>
                        </div>
                        <span class="inline-flex items-center gap-1 text-xs text-slate-500">
                            <x-lucide-lock class="w-3.5 h-3.5" /> Permanen
                        </span>
                    </div>

                    <div class="mt-5 space-y-4">
                        @foreach ($employee->movements as $mov)
                            <div class="relative pl-6 pb-4 border-l-2 {{ $mov->end_date === null ? 'border-blue-600' : 'border-slate-200' }} last:pb-0">
                                <span class="absolute -left-[7px] top-1 h-3 w-3 rounded-full {{ $mov->end_date === null ? 'bg-blue-600 ring-4 ring-blue-100' : 'bg-slate-300' }}"></span>

                                <div class="rounded-lg border border-slate-200 bg-slate-50/50 p-4">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset {{ $mov->movement_type->badgeClasses() }}">
                                                {{ $mov->movement_type->label() }}
                                            </span>
                                            @if ($mov->end_date === null)
                                                <span class="inline-flex items-center rounded-full bg-blue-50 px-2 py-0.5 text-[11px] font-medium text-blue-700">Penugasan Aktif</span>
                                            @endif
                                            @if ($mov->decree_number)
                                                <span class="text-xs font-mono text-slate-500">No. SK: {{ $mov->decree_number }}</span>
                                            @endif
                                        </div>
                                        <span class="text-xs font-medium text-slate-700 tabular-nums">
                                            {{ $mov->effective_date->format('d M Y') }} — {{ $mov->end_date ? $mov->end_date->format('d M Y') : 'Saat Ini' }}
                                        </span>
                                    </div>

                                    <div class="mt-3 grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
                                        @if ($mov->fromPosition)
                                            <div class="rounded-md bg-white border border-slate-200 p-2.5">
                                                <p class="text-[11px] uppercase tracking-wider text-slate-400">Sebelumnya</p>
                                                <p class="mt-0.5 font-medium text-slate-700">{{ $mov->fromPosition->name }}</p>
                                                <p class="text-slate-500">{{ $mov->fromDepartment?->name }}{{ $mov->fromSection ? ' / '.$mov->fromSection->name : '' }}</p>
                                            </div>
                                        @endif
                                        <div class="rounded-md bg-white border border-slate-200 p-2.5 {{ $mov->fromPosition ? '' : 'md:col-span-2' }}">
                                            <p class="text-[11px] uppercase tracking-wider text-slate-400">Penugasan Berlaku</p>
                                            <p class="mt-0.5 font-semibold text-slate-900">{{ $mov->toPosition->name }}</p>
                                            <p class="text-slate-600">{{ $mov->toDepartment->name }}{{ $mov->toSection ? ' / '.$mov->toSection->name : '' }} · {{ $mov->toWorkLocation->name }}</p>
                                            <p class="text-slate-500 mt-0.5">{{ $mov->to_employment_type->label() }} · Status: {{ $mov->to_employment_status->label() }}</p>
                                        </div>
                                    </div>

                                    <p class="mt-2.5 text-xs text-slate-600">
                                        <strong class="text-slate-700">Alasan:</strong> {{ $mov->reason }}
                                    </p>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif

        <!-- TAB 3: Contract History -->
        @if ($activeTab === 'contracts')
            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">Riwayat Kontrak Kerja (PKWT / PKWTT)</h2>
                        <p class="text-xs text-slate-500">Dasar pemeriksaan kelayakan administrasi &amp; masa kerja pengangkatan karyawan tetap.</p>
                    </div>
                    @can('contracts.manage')
                        <button type="button" wire:click="openContractModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer">
                            <x-lucide-plus class="w-3.5 h-3.5" />
                            <span>Tambah / Perpanjang Kontrak</span>
                        </button>
                    @endcan
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Nomor Kontrak</th>
                                <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Jenis Kontrak</th>
                                <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Masa Berlaku</th>
                                <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Status</th>
                                <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Catatan</th>
                                <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Berkas</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($employee->contracts as $contract)
                                <tr>
                                    <td class="px-5 py-3.5 font-mono text-xs font-medium text-slate-900">{{ $contract->contract_number }}</td>
                                    <td class="px-5 py-3.5 text-xs text-slate-700">{{ $contract->contract_type->label() }}</td>
                                    <td class="px-5 py-3.5 text-xs text-slate-700 tabular-nums">
                                        {{ $contract->start_date->format('d M Y') }} — {{ $contract->end_date ? $contract->end_date->format('d M Y') : 'Tetap (PKWTT)' }}
                                    </td>
                                    <td class="px-5 py-3.5">
                                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset {{ $contract->status->badgeClasses() }}">
                                            {{ $contract->status->label() }}
                                        </span>
                                    </td>
                                    <td class="px-5 py-3.5 text-xs text-slate-600">{{ $contract->notes ?? '-' }}</td>
                                    <td class="px-5 py-3.5 text-right">
                                        @if ($contract->document_path)
                                            <a href="{{ route('employees.contracts.download', [$employee, $contract]) }}" class="inline-flex items-center gap-1 text-xs font-medium text-blue-700 hover:text-blue-800">
                                                <x-lucide-download class="w-3.5 h-3.5" /> Unduh
                                            </a>
                                        @else
                                            <span class="text-xs text-slate-400">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-5 py-8 text-center text-sm text-slate-500">Belum ada kontrak tercatat.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <!-- TAB 4: Employee Documents -->
        @if ($activeTab === 'documents')
            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">Arsip Dokumen Administrasi Karyawan</h2>
                        <p class="text-xs text-slate-500">Disimpan pada private storage terotorisasi (KTP, Ijazah, PKWT, SK, Sertifikat).</p>
                    </div>
                    @can('documents.manage')
                        <button type="button" wire:click="openDocumentModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer">
                            <x-lucide-upload class="w-3.5 h-3.5" />
                            <span>Unggah Dokumen</span>
                        </button>
                    @endcan
                </div>
                <div class="divide-y divide-slate-100">
                    @forelse ($employee->documents as $doc)
                        <div class="px-6 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:bg-slate-50/60">
                            <div class="flex items-start gap-3">
                                <div class="h-10 w-10 rounded-lg bg-slate-100 text-slate-600 flex items-center justify-center shrink-0">
                                    <x-lucide-file-text class="w-5 h-5" />
                                </div>
                                <div>
                                    <p class="text-sm font-medium text-slate-900">{{ $doc->title }}</p>
                                    <p class="text-xs text-slate-500">
                                        {{ $doc->document_type->label() }}
                                        @if ($doc->document_number) · No: <span class="font-mono">{{ $doc->document_number }}</span> @endif
                                        · {{ $doc->original_filename }} ({{ $doc->humanFileSize() }})
                                    </p>
                                    @if ($doc->expiry_date)
                                        <p class="text-[11px] text-slate-400 mt-0.5">Berlaku s/d {{ $doc->expiry_date->format('d M Y') }}</p>
                                    @endif
                                </div>
                            </div>
                            <div class="flex items-center gap-2 shrink-0">
                                <a
                                    href="{{ route('employees.documents.download', [$employee, $doc]) }}"
                                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100"
                                >
                                    <x-lucide-download class="w-3.5 h-3.5" /> Unduh
                                </a>
                                @can('documents.manage')
                                    <button
                                        type="button"
                                        wire:click="confirmDeleteDocument({{ $doc->id }})"
                                        class="inline-flex items-center gap-1 rounded-lg border border-red-200 px-2.5 py-1.5 text-xs font-medium text-red-700 hover:bg-red-50 cursor-pointer"
                                    >
                                        <x-lucide-trash-2 class="w-3.5 h-3.5" />
                                    </button>
                                @endcan
                            </div>
                        </div>
                    @empty
                        <div class="px-6 py-10 text-center text-sm text-slate-500">
                            Belum ada dokumen yang diunggah untuk karyawan ini.
                        </div>
                    @endforelse
                </div>
            </div>
        @endif

        <!-- TAB 5: Full Performance Dossier (Sections 6–14) -->
        @if ($activeTab === 'performance' && $dossier)
            @php
                $isLatestComplete = $dossier['is_complete'];
                $latestAssessmentResult = $dossier['assessment_result'];
                $latestSnapshot = $dossier['latest_snapshot'];
                $historicalSummary = $dossier['historical_summary'];
                $latestRecommendation = $dossier['recommendation'];
                $qcSummary = $dossier['qc_summary'];
                $hseFiveSSummary = $dossier['hse_five_s_summary'];
                $peerSnapshot = $dossier['peer_ranking_snapshot'];
            @endphp

            <div class="space-y-6">
                <!-- Section 6: Automated Final Score, Period Selector & SHA-256 Immutable Snapshot -->
                <div class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
                    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 pb-4 border-b border-slate-100">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-900">Ringkasan Penilaian Otomatis &amp; Snapshot SHA-256</h2>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Skor dihitung otomatis dari 6 sumber operasional aktual; data yang belum tersedia tidak dinilai nol.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2.5">
                            @if ($periods->isNotEmpty())
                                <select wire:model.live="selectedPeriodId" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800">
                                    @foreach ($periods as $p)
                                        <option value="{{ $p->id }}">{{ $p->code }} — {{ $p->name }}</option>
                                    @endforeach
                                </select>
                            @endif
                            <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium ring-1 ring-inset {{ $isLatestComplete ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20' }}">
                                @if ($isLatestComplete)
                                    <x-lucide-shield-check class="w-3.5 h-3.5" />
                                    COMPLETE ({{ $latestAssessmentResult->period->code }})
                                @else
                                    <x-lucide-clock class="w-3.5 h-3.5" />
                                    PENDING ASSESSMENT
                                @endif
                            </span>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div class="rounded-lg border {{ $isLatestComplete ? 'border-blue-200 bg-blue-50/30' : 'border-slate-200 bg-slate-50' }} p-4">
                            <p class="text-xs text-slate-500">Final Score Periode</p>
                            <p class="mt-1 text-2xl font-semibold font-mono tabular-nums {{ $isLatestComplete ? 'text-slate-900' : 'text-slate-400' }}">
                                {{ $isLatestComplete ? $latestAssessmentResult->formattedFinalScore() : '—' }}
                            </p>
                            <p class="mt-1 text-[11px] text-slate-500">
                                @if ($isLatestComplete)
                                    Profil KPI: <span class="font-mono font-semibold">{{ $latestAssessmentResult->profile?->code ?? '—' }}</span>
                                @else
                                    Menunggu kelengkapan sumber wajib
                                @endif
                            </p>
                        </div>

                        <div class="rounded-lg border {{ ($historicalSummary && $historicalSummary['has_history']) ? 'border-emerald-200 bg-emerald-50/40' : 'border-slate-200 bg-slate-50' }} p-4">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-xs text-slate-500">Skor Kumulatif Historis</p>
                                @if ($historicalSummary && $historicalSummary['has_history'])
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $historicalSummary['trend_direction']->badgeClasses() }}">
                                        {{ $historicalSummary['trend_direction']->shortLabel() }}
                                    </span>
                                @endif
                            </div>
                            <p class="mt-1 text-2xl font-semibold font-mono tabular-nums {{ ($historicalSummary && $historicalSummary['has_history']) ? 'text-slate-900' : 'text-slate-400' }}">
                                {{ ($historicalSummary && $historicalSummary['has_history']) ? $historicalSummary['cumulative_score'] : '—' }}
                            </p>
                            <p class="mt-1 text-[11px] text-slate-500">
                                {{ ($historicalSummary && $historicalSummary['has_history']) ? $historicalSummary['weighting_scheme_label'] : 'Belum ada riwayat lengkap' }}
                            </p>
                        </div>

                        <div class="rounded-lg border {{ ($latestRecommendation && $latestRecommendation->eligibility_passed) ? 'border-emerald-200 bg-emerald-50/40' : 'border-slate-200 bg-slate-50' }} p-4">
                            <p class="text-xs text-slate-500">Status Karyawan Tetap (PKWTT)</p>
                            @if ($latestRecommendation)
                                <p class="mt-1 text-sm font-semibold {{ $latestRecommendation->eligibility_passed ? 'text-emerald-800' : 'text-amber-700' }}">
                                    {{ $latestRecommendation->system_recommendation->shortLabel() }}
                                </p>
                                <p class="mt-1 text-[11px] text-slate-500">
                                    {{ $latestRecommendation->score_category->shortLabel() }} · {{ $latestRecommendation->management_decision->shortLabel() }}
                                </p>
                            @else
                                <p class="mt-1 text-sm font-semibold text-slate-700">{{ $employee->employment_type->label() }}</p>
                                <p class="mt-1 text-[11px] text-slate-500">Belum dievaluasi pada periode ini</p>
                            @endif
                        </div>

                        <div class="rounded-lg border border-slate-200 bg-slate-50 p-4">
                            <p class="text-xs text-slate-500">Peringkat Kelompok Sejawat</p>
                            @if ($peerSnapshot && $peerSnapshot['company_rank'] !== null)
                                <p class="mt-1 text-2xl font-semibold font-mono tabular-nums text-slate-900">
                                    #{{ $peerSnapshot['company_rank'] }}<span class="text-xs font-normal text-slate-500"> / {{ $peerSnapshot['company_total'] }}</span>
                                </p>
                                <p class="mt-1 text-[11px] text-slate-500">
                                    Dept #{{ $peerSnapshot['department_rank'] ?? '—' }}/{{ $peerSnapshot['department_total'] }} · Persentil {{ $peerSnapshot['company_percentile'] }}%
                                </p>
                            @else
                                <p class="mt-1 text-lg font-semibold text-slate-400">Belum Diperingkat</p>
                                <p class="mt-1 text-[11px] text-slate-500">Menunggu status COMPLETE</p>
                            @endif
                        </div>
                    </div>

                    @if ($latestSnapshot)
                        <div class="rounded-lg border border-slate-200 bg-slate-50/70 px-4 py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="inline-flex items-center gap-1 font-semibold {{ $dossier['snapshot_integrity_ok'] ? 'text-emerald-700' : 'text-red-700' }}">
                                    <x-lucide-shield-check class="w-4 h-4" />
                                    {{ $dossier['snapshot_integrity_ok'] ? 'Snapshot SHA-256 Terverifikasi Utuh' : 'Peringatan Integritas Snapshot!' }}
                                </span>
                                <span class="text-slate-400">·</span>
                                <span class="font-mono text-slate-600">v{{ $latestSnapshot->version_number }} · {{ substr($latestSnapshot->snapshot_hash, 0, 20) }}…</span>
                            </div>
                            <span class="text-[11px] text-slate-500 tabular-nums">
                                Kalkulasi: {{ $latestSnapshot->created_at?->format('d M Y, H:i') ?? '—' }}
                            </span>
                        </div>
                    @endif
                </div>

                <!-- Section 7: 6-Source Weighted Assessment Breakdown -->
                <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                    <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-900">Rincian 6 Sumber Penilaian &amp; Kontribusi Bobot</h3>
                            <p class="text-xs text-slate-500">Periode {{ $dossier['period']?->code ?? '—' }} ({{ $dossier['period_start'] }} s/d {{ $dossier['period_end'] }})</p>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200 text-xs">
                            <thead class="bg-slate-50">
                                <tr>
                                    <th class="px-5 py-3 text-left font-semibold text-slate-600">Sumber Data</th>
                                    <th class="px-5 py-3 text-left font-semibold text-slate-600">Status Kelengkapan</th>
                                    <th class="px-5 py-3 text-right font-semibold text-slate-600">Bobot (%)</th>
                                    <th class="px-5 py-3 text-right font-semibold text-slate-600">Skor Sumber</th>
                                    <th class="px-5 py-3 text-right font-semibold text-slate-600">Kontribusi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($dossier['source_breakdown_rows'] as $row)
                                    <tr>
                                        <td class="px-5 py-3 text-slate-800 font-medium">{{ $row['label'] }}</td>
                                        <td class="px-5 py-3">
                                            @if ($row['is_complete'])
                                                <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700">
                                                    Complete (Otomatis)
                                                </span>
                                            @elseif (! $row['is_required'])
                                                <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">
                                                    Tidak Wajib (Bobot 0%)
                                                </span>
                                            @else
                                                <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700">
                                                    Incomplete (Pending)
                                                </span>
                                            @endif
                                        </td>
                                        <td class="px-5 py-3 text-right font-mono text-slate-600 tabular-nums">
                                            {{ $row['weight_pct'] !== null ? $row['weight_pct'].'%' : '—' }}
                                        </td>
                                        <td class="px-5 py-3 text-right font-mono font-semibold tabular-nums {{ $row['score'] !== null ? 'text-slate-900' : 'text-slate-400' }}">
                                            {{ $row['score'] ?? '—' }}
                                        </td>
                                        <td class="px-5 py-3 text-right font-mono font-semibold tabular-nums {{ $row['weighted_contribution'] !== null ? 'text-blue-700' : 'text-slate-400' }}">
                                            {{ $row['weighted_contribution'] ?? '—' }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Section 8: IE Skill Matrix (L0-L4) & Section 10: QC Defect Attribution -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <!-- Section 8: IE Skill Matrix -->
                    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                        <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
                            <div>
                                <h3 class="text-sm font-semibold text-slate-900">Matriks Keahlian IE (Level L0–L4)</h3>
                                <p class="text-xs text-slate-500">Hanya diperbarui melalui asesmen terverifikasi IE</p>
                            </div>
                            <span class="text-xs font-mono font-medium text-slate-500">{{ $dossier['skills']->count() }} kompetensi</span>
                        </div>
                        <div class="divide-y divide-slate-100">
                            @forelse ($dossier['skills'] as $skill)
                                <div class="px-5 py-3 flex items-center justify-between gap-3 text-xs">
                                    <div class="min-w-0">
                                        <p class="font-medium text-slate-900 truncate">{{ $skill->skillCategory?->name ?? 'Kompetensi' }}</p>
                                        <p class="text-[11px] text-slate-500 font-mono">
                                            {{ $skill->skillCategory?->code }} · Asesmen: {{ $skill->last_assessed_at?->format('d M Y') ?? '—' }}
                                        </p>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0">
                                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-semibold ring-1 ring-inset {{ $skill->current_level->badgeClasses() }}">
                                            {{ $skill->current_level->code() }} · {{ $skill->current_level->shortLabel() }}
                                        </span>
                                    </div>
                                </div>
                            @empty
                                <div class="px-5 py-8 text-center text-xs text-slate-500">Belum ada kompetensi skill IE terverifikasi.</div>
                            @endforelse
                        </div>
                    </div>

                    <!-- Section 10: QC Defect Attribution Summary -->
                    <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
                        <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                            <div>
                                <h3 class="text-sm font-semibold text-slate-900">Atribusi Kualitas &amp; Cacat QC</h3>
                                <p class="text-xs text-slate-500">Hanya defect akar masalah Operator yang memengaruhi skor</p>
                            </div>
                            <span class="text-xs font-mono text-slate-500">{{ $qcSummary['inspections_count'] }} inspeksi</span>
                        </div>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                            <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                                <p class="text-[11px] text-slate-500">Qty Diperiksa</p>
                                <p class="mt-1 text-base font-semibold font-mono text-slate-900 tabular-nums">{{ number_format($qcSummary['total_inspected_qty']) }}</p>
                            </div>
                            <div class="rounded-lg bg-emerald-50/60 border border-emerald-200 p-3">
                                <p class="text-[11px] text-slate-500">First Pass Yield</p>
                                <p class="mt-1 text-base font-semibold font-mono text-emerald-700 tabular-nums">{{ $qcSummary['fpy_rate'] !== null ? $qcSummary['fpy_rate'].'%' : '—' }}</p>
                            </div>
                            <div class="rounded-lg bg-red-50/50 border border-red-200 p-3">
                                <p class="text-[11px] text-slate-500">Defect Operator</p>
                                <p class="mt-1 text-base font-semibold font-mono text-red-700 tabular-nums">{{ number_format($qcSummary['operator_defect_qty']) }}</p>
                            </div>
                            <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                                <p class="text-[11px] text-slate-500">Eksternal (0 Penalti)</p>
                                <p class="mt-1 text-base font-semibold font-mono text-slate-700 tabular-nums">{{ number_format($qcSummary['external_defect_qty']) }}</p>
                            </div>
                        </div>
                        @if ($qcSummary['recent_defects']->isNotEmpty())
                            <div class="divide-y divide-slate-100 border border-slate-200 rounded-lg overflow-hidden text-xs">
                                @foreach ($qcSummary['recent_defects']->take(4) as $def)
                                    <div class="px-3 py-2 flex items-center justify-between gap-2">
                                        <span class="text-slate-700 truncate">{{ $def->category?->name }} ({{ $def->defect_qty }} pcs)</span>
                                        <span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-medium {{ $def->affects_operator_score ? 'bg-red-50 text-red-700' : 'bg-slate-100 text-slate-600' }}">
                                            {{ $def->rootCause?->name ?? '—' }}
                                        </span>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Section 9: HRD Disciplinary & Training + Section 11: HSE & 5S Compliance -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <!-- Section 9: Disciplinary & Mandatory Training -->
                    <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
                        <div class="pb-3 border-b border-slate-100">
                            <h3 class="text-sm font-semibold text-slate-900">Catatan Disiplin (SP) &amp; Pelatihan Wajib HRD</h3>
                            <p class="text-xs text-slate-500">Surat peringatan aktif dan kepatuhan pelatihan wajib</p>
                        </div>

                        <div class="space-y-2">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Surat Peringatan ({{ $dossier['disciplinary_records']->count() }})</p>
                            @forelse ($dossier['disciplinary_records']->take(4) as $sp)
                                <div class="rounded-lg border border-slate-200 p-2.5 flex items-center justify-between gap-2 text-xs">
                                    <div>
                                        <p class="font-medium text-slate-900">{{ $sp->letter_type->label() }} · <span class="font-mono text-slate-500">{{ $sp->letter_number }}</span></p>
                                        <p class="text-[11px] text-slate-500">{{ $sp->issued_date->format('d M Y') }} s/d {{ $sp->valid_until?->format('d M Y') ?? '—' }}</p>
                                    </div>
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $sp->status->badgeClasses() }}">
                                        {{ $sp->status->label() }}
                                    </span>
                                </div>
                            @empty
                                <p class="text-xs text-emerald-700 bg-emerald-50/50 border border-emerald-200 rounded-lg px-3 py-2">
                                    Bersih — tidak ada catatan surat peringatan (SP).
                                </p>
                            @endforelse
                        </div>

                        <div class="space-y-2 pt-2">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Riwayat Pelatihan ({{ $dossier['training_records']->count() }})</p>
                            @forelse ($dossier['training_records']->take(5) as $tr)
                                <div class="rounded-lg border border-slate-200 p-2.5 flex items-center justify-between gap-2 text-xs">
                                    <div class="min-w-0">
                                        <p class="font-medium text-slate-800 truncate">{{ $tr->training_name }}</p>
                                        <p class="text-[11px] text-slate-500">{{ $tr->scheduled_date?->format('d M Y') ?? '—' }}{{ $tr->is_mandatory ? ' · Wajib' : '' }}</p>
                                    </div>
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset shrink-0 {{ $tr->completion_status->badgeClasses() }}">
                                        {{ $tr->completion_status->label() }}
                                    </span>
                                </div>
                            @empty
                                <p class="text-xs text-slate-500">Belum ada catatan pelatihan.</p>
                            @endforelse
                        </div>
                    </div>

                    <!-- Section 11: HSE & 5S Compliance -->
                    <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
                        <div class="pb-3 border-b border-slate-100">
                            <h3 class="text-sm font-semibold text-slate-900">Kepatuhan K3 (HSE) &amp; 5 Pilar Audit 5S</h3>
                            <p class="text-xs text-slate-500">Hanya atribusi individu yang memengaruhi skor karyawan</p>
                        </div>

                        <div class="grid grid-cols-3 gap-3 text-xs">
                            <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                                <p class="text-[11px] text-slate-500">Inspeksi HSE</p>
                                <p class="mt-1 text-base font-semibold font-mono text-slate-900 tabular-nums">{{ $hseFiveSSummary['hse_inspections_count'] }}</p>
                                <p class="text-[10px] text-slate-500">APD Patuh: {{ $hseFiveSSummary['ppe_compliant_count'] }}</p>
                            </div>
                            <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                                <p class="text-[11px] text-slate-500">Pelanggaran K3</p>
                                <p class="mt-1 text-base font-semibold font-mono {{ $hseFiveSSummary['violations']->isEmpty() ? 'text-emerald-700' : 'text-red-700' }} tabular-nums">{{ $hseFiveSSummary['violations']->count() }}</p>
                                <p class="text-[10px] text-slate-500">Lapor Bahaya: {{ $hseFiveSSummary['hazard_reports_count'] }}</p>
                            </div>
                            <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                                <p class="text-[11px] text-slate-500">Audit 5S Individu</p>
                                <p class="mt-1 text-base font-semibold font-mono text-slate-900 tabular-nums">{{ $hseFiveSSummary['five_s_audits_count'] }}</p>
                                <p class="text-[10px] text-slate-500">Skor: {{ $hseFiveSSummary['five_s_pillars']['Total 5S'] ?? '—' }}</p>
                            </div>
                        </div>

                        @if ($hseFiveSSummary['five_s_pillars'])
                            <div class="space-y-1.5">
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Rincian 5 Pilar 5S</p>
                                <div class="grid grid-cols-5 gap-2 text-center">
                                    @foreach (['Seiri (Ringkas)', 'Seiton (Rapi)', 'Seiso (Resik)', 'Seiketsu (Rawat)', 'Shitsuke (Rajin)'] as $pillar)
                                        <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-2">
                                            <p class="text-[10px] text-slate-500 truncate">{{ explode(' ', $pillar)[0] }}</p>
                                            <p class="mt-0.5 text-xs font-mono font-semibold text-slate-900">{{ $hseFiveSSummary['five_s_pillars'][$pillar] }}</p>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @if ($hseFiveSSummary['violations']->isNotEmpty())
                            <div class="space-y-1.5">
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Catatan Pelanggaran K3</p>
                                @foreach ($hseFiveSSummary['violations']->take(3) as $v)
                                    <div class="rounded-lg border border-slate-200 p-2.5 flex items-center justify-between gap-2 text-xs">
                                        <span class="text-slate-800 truncate">{{ $v->violation_date->format('d M Y') }} · {{ $v->description }}</span>
                                        <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset shrink-0 {{ $v->severity->badgeClasses() }}">{{ $v->severity->label() }}</span>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Section 12: Multi-Year Historical Trend Chart.js + Cross-Position Timeline -->
                @if ($historicalSummary && $historicalSummary['has_history'])
                    <div class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
                        <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-slate-100">
                            <div>
                                <h3 class="text-sm font-semibold text-slate-900">
                                    Grafik Tren &amp; Histori Performa Multi-Tahun ({{ $historicalSummary['years_count'] }} Tahun)
                                </h3>
                                <p class="text-xs text-slate-500">Pembobotan otomatis lintas jabatan: {{ $historicalSummary['weighting_scheme_label'] }}</p>
                            </div>
                            <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset {{ $historicalSummary['trend_direction']->badgeClasses() }}">
                                {{ $historicalSummary['trend_direction']->label() }}
                            </span>
                        </div>

                        <div class="grid grid-cols-1 lg:grid-cols-5 gap-6 items-center">
                            <div
                                class="lg:col-span-2 h-52 relative"
                                wire:key="emp-hist-chart-{{ $employee->id }}-{{ count($dossier['historical_chart_labels']) }}"
                                x-data
                                x-init="(() => {
                                    const cfg = {
                                        type: 'line',
                                        data: {
                                            labels: @js($dossier['historical_chart_labels']),
                                            datasets: [{
                                                label: 'Skor Tahunan',
                                                data: @js($dossier['historical_chart_scores']),
                                                borderColor: '#059669',
                                                backgroundColor: 'rgba(5, 150, 105, 0.10)',
                                                fill: true,
                                                tension: 0.3,
                                                borderWidth: 2.5,
                                                pointRadius: 5,
                                                pointBackgroundColor: '#059669',
                                                pointBorderColor: '#ffffff',
                                                pointBorderWidth: 2,
                                            }]
                                        },
                                        options: {
                                            responsive: true,
                                            maintainAspectRatio: false,
                                            plugins: { legend: { display: false } },
                                            scales: {
                                                y: { min: 60, max: 100, ticks: { color: '#64748b' }, grid: { color: '#f1f5f9' } },
                                                x: { ticks: { color: '#334155', font: { size: 11, weight: '600' } }, grid: { display: false } }
                                            }
                                        }
                                    };
                                    const boot = () => window.mountEpmsChart ? window.mountEpmsChart($refs.canvas, cfg) : setTimeout(boot, 40);
                                    $nextTick(boot);
                                })()"
                            >
                                <canvas x-ref="canvas"></canvas>
                            </div>

                            <div class="lg:col-span-3 space-y-3">
                                @foreach ($historicalSummary['timeline'] as $yr)
                                    @php $pct = min(100, max(0, (float) $yr['average_score'])); @endphp
                                    <div class="rounded-lg bg-slate-50 border border-slate-200 p-3 space-y-1.5 text-xs">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <span class="font-semibold text-slate-900">Tahun {{ $yr['year_index'] }} ({{ $yr['assessment_year'] }})</span>
                                            <span class="font-mono text-slate-700">
                                                Skor <strong>{{ $yr['average_score'] }}</strong> × {{ $yr['applied_weight_pct'] }}% = <strong class="text-slate-900">{{ $yr['weighted_contribution'] }}</strong>
                                            </span>
                                        </div>
                                        <div class="h-2 w-full rounded-full bg-slate-200 overflow-hidden">
                                            <div class="h-full rounded-full {{ $pct >= 90 ? 'bg-emerald-600' : ($pct >= 80 ? 'bg-blue-600' : 'bg-amber-500') }}" style="width: {{ $pct }}%"></div>
                                        </div>
                                        <div class="flex flex-wrap gap-1.5 pt-0.5">
                                            @foreach ($yr['positions_held'] as $pos)
                                                <span class="inline-flex items-center gap-1 rounded bg-white border border-slate-200 px-2 py-0.5 text-[11px] text-slate-700">
                                                    {{ $pos['position'] }}
                                                    @if (! empty($pos['kpi_profile']))
                                                        <span class="font-mono text-blue-700 font-semibold">[{{ $pos['kpi_profile'] }}]</span>
                                                    @endif
                                                </span>
                                            @endforeach
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endif

                <!-- Section 13 & 14: 6-Rule Permanent Employment (PKWTT) Eligibility Gate & Dossier PDF CTA -->
                <div class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-slate-100">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-900">Gerbang Kelayakan 6 Kriteria Pengangkatan Karyawan Tetap (PKWTT)</h3>
                            <p class="text-xs text-slate-500">Evaluasi objektif berbasis data — keputusan akhir berada pada Manajemen PT YoungHyun Star</p>
                        </div>
                        <a
                            href="{{ route('reports.employee-dossier.pdf', ['employee' => $employee->id, 'period_id' => $selectedPeriodId ?: null]) }}"
                            class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800 transition self-start sm:self-auto"
                        >
                            <x-lucide-file-down class="w-3.5 h-3.5" />
                            <span>Unduh Dossier Lengkap (PDF)</span>
                        </a>
                    </div>

                    @if ($latestRecommendation)
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            @foreach ($latestRecommendation->eligibility_checks_json ?? [] as $chk)
                                <div class="rounded-lg border {{ ($chk['passed'] ?? false) ? 'border-emerald-200 bg-emerald-50/40' : 'border-red-200 bg-red-50/40' }} p-3 text-xs flex items-start gap-2.5">
                                    @if ($chk['passed'] ?? false)
                                        <x-lucide-check-circle-2 class="w-4 h-4 text-emerald-600 shrink-0 mt-0.5" />
                                    @else
                                        <x-lucide-x-circle class="w-4 h-4 text-red-600 shrink-0 mt-0.5" />
                                    @endif
                                    <div class="min-w-0">
                                        <p class="font-semibold text-slate-900">{{ $chk['label'] ?? 'Kriteria' }}</p>
                                        <p class="text-slate-600 mt-0.5">{{ $chk['detail'] ?? '' }}</p>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        <div class="rounded-lg bg-slate-50 border border-slate-200 px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-xs">
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="text-slate-500">Rekomendasi Sistem:</span>
                                <span class="inline-flex rounded-full px-2.5 py-0.5 font-medium ring-1 ring-inset {{ $latestRecommendation->system_recommendation->badgeClasses() }}">
                                    {{ $latestRecommendation->system_recommendation->label() }}
                                </span>
                                <span class="text-slate-500">Keputusan Manajemen:</span>
                                <span class="inline-flex rounded-full px-2.5 py-0.5 font-medium ring-1 ring-inset {{ $latestRecommendation->management_decision->badgeClasses() }}">
                                    {{ $latestRecommendation->management_decision->label() }}
                                </span>
                            </div>
                            @if ($latestRecommendation->decree_number)
                                <span class="font-mono text-slate-700">No. SK: <strong>{{ $latestRecommendation->decree_number }}</strong></span>
                            @endif
                        </div>
                    @else
                        <p class="text-xs text-slate-500">
                            Belum ada evaluasi rekomendasi pengangkatan karyawan tetap (PKWTT) yang dijalankan untuk karyawan ini pada periode terpilih.
                        </p>
                    @endif
                </div>
            </div>
        @endif

        <!-- MODAL: Record Movement -->
        @if ($showMovementModal)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showMovementModal', false)">
                <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden my-8">
                    <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                        <h3 class="text-base font-semibold text-slate-900">Catat Mutasi / Perubahan Jabatan</h3>
                        <button type="button" wire:click="$set('showMovementModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                    </div>
                    <form wire:submit="saveMovement" class="p-6 space-y-4 max-h-[78vh] overflow-y-auto">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Jenis Pergerakan *</label>
                                <select wire:model="movement_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($movementTypes as $mt)
                                        <option value="{{ $mt->value }}">{{ $mt->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Efektif *</label>
                                <input type="date" wire:model="effective_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                @error('effective_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Departemen Tujuan *</label>
                                <select wire:model.live="to_department_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($departments as $dept)
                                        <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Jabatan Tujuan *</label>
                                <select wire:model="to_position_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    <option value="">-- Pilih Jabatan --</option>
                                    @foreach ($movementPositions as $pos)
                                        <option value="{{ $pos->id }}">{{ $pos->name }}</option>
                                    @endforeach
                                </select>
                                @error('to_position_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Tipe Kerja *</label>
                                <select wire:model="to_employment_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($employmentTypes as $type)
                                        <option value="{{ $type->value }}">{{ $type->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Status Kerja *</label>
                                <select wire:model="to_employment_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($employmentStatuses as $st)
                                        <option value="{{ $st->value }}">{{ $st->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Atasan Langsung Baru</label>
                                <select wire:model="to_supervisor_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    <option value="">-- Tidak Ada --</option>
                                    @foreach ($supervisors as $sup)
                                        <option value="{{ $sup->id }}">{{ $sup->full_name }} ({{ $sup->employee_code }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Nomor SK</label>
                                <input type="text" wire:model="decree_number" placeholder="SK-MUT-2026-021" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            </div>
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Mutasi *</label>
                                <textarea wire:model="movement_reason" rows="3" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                                @error('movement_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                            <button type="button" wire:click="$set('showMovementModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                            <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Mutasi</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        <!-- MODAL: Add Contract -->
        @if ($showContractModal)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showContractModal', false)">
                <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                    <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                        <h3 class="text-base font-semibold text-slate-900">Tambah / Perpanjang Kontrak Kerja</h3>
                        <button type="button" wire:click="$set('showContractModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                    </div>
                    <form wire:submit="saveContract" class="p-6 space-y-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nomor Kontrak *</label>
                            <input type="text" wire:model="contract_number" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('contract_number') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Jenis Kontrak *</label>
                                <select wire:model.live="contract_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($contractTypes as $ct)
                                        <option value="{{ $ct->value }}">{{ $ct->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Status *</label>
                                <select wire:model="contract_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($contractStatuses as $cs)
                                        <option value="{{ $cs->value }}">{{ $cs->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Mulai *</label>
                                <input type="date" wire:model="contract_start_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                @error('contract_start_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Berakhir</label>
                                <input type="date" wire:model="contract_end_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" @disabled($contract_type === 'pkwtt')>
                                @error('contract_end_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Scan Dokumen Kontrak (PDF/JPG/PNG, maks 5MB)</label>
                            <input type="file" wire:model="contract_file" accept=".pdf,image/*" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-medium">
                            @error('contract_file') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Catatan</label>
                            <textarea wire:model="contract_notes" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        </div>
                        <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                            <button type="button" wire:click="$set('showContractModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                            <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Kontrak</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        <!-- MODAL: Upload Document -->
        @if ($showDocumentModal)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showDocumentModal', false)">
                <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                    <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                        <h3 class="text-base font-semibold text-slate-900">Unggah Dokumen Karyawan</h3>
                        <button type="button" wire:click="$set('showDocumentModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                    </div>
                    <form wire:submit="saveDocument" class="p-6 space-y-4">
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Jenis Dokumen *</label>
                                <select wire:model="doc_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($documentTypes as $dt)
                                        <option value="{{ $dt->value }}">{{ $dt->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Nomor Dokumen</label>
                                <input type="text" wire:model="doc_number" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Judul Dokumen *</label>
                            <input type="text" wire:model="doc_title" placeholder="Contoh: Scan KTP Asli" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('doc_title') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Terbit</label>
                                <input type="date" wire:model="doc_issued_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Kadaluarsa</label>
                                <input type="date" wire:model="doc_expiry_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Berkas (PDF/JPG/PNG/WEBP, maks 5MB) *</label>
                            <input type="file" wire:model="doc_file" accept=".pdf,image/*" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-medium">
                            @error('doc_file') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                            <button type="button" wire:click="$set('showDocumentModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                            <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Unggah</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        <!-- MODAL: Confirm Document Delete with Audit Reason -->
        @if ($showDeleteDocModal)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showDeleteDocModal', false)">
                <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-md overflow-hidden">
                    <div class="px-6 py-4 border-b border-slate-200">
                        <h3 class="text-base font-semibold text-slate-900">Hapus Dokumen Karyawan</h3>
                        <p class="text-xs text-slate-500 mt-0.5">Penghapusan akan tercatat secara permanen di Jejak Audit.</p>
                    </div>
                    <form wire:submit="deleteDocument" class="p-6 space-y-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Penghapusan *</label>
                            <textarea wire:model="delete_doc_reason" rows="2" placeholder="Contoh: Berkas rusak / diganti versi terbaru" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                            @error('delete_doc_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex justify-end gap-2">
                            <button type="button" wire:click="$set('showDeleteDocModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                            <button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700 cursor-pointer">Hapus Dokumen</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        <!-- MODAL: Provision NIK Login & Auto-Send Password to Employee Email -->
        @if ($showCredentialsModal)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showCredentialsModal', false)">
                <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                    <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                        <div>
                            <h3 class="text-base font-semibold text-slate-900">Akses Login NIK &amp; Kirim Kata Sandi Otomatis</h3>
                            <p class="text-xs text-slate-500 mt-0.5">PT YoungHyun Star — Pembuatan akun portal karyawan &amp; pengiriman kredensial email.</p>
                        </div>
                        <button type="button" wire:click="$set('showCredentialsModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                    </div>

                    <div class="p-6 space-y-4">
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-4 text-xs space-y-2">
                            <div class="flex justify-between">
                                <span class="text-slate-500">Karyawan</span>
                                <span class="font-semibold text-slate-900">{{ $employee->full_name }}</span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-slate-500">NIK Login (Username)</span>
                                <span class="font-mono font-semibold text-slate-900">{{ $employee->employee_code }}</span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-slate-500">Email Tujuan (Opsional — Pribadi / Perusahaan)</span>
                                <span class="font-mono text-slate-800">{{ $employee->email ?? 'Tidak ada (Login NIK saja)' }}</span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-slate-500">Status Akun Saat Ini</span>
                                <span class="font-medium {{ $employee->user ? 'text-emerald-700' : 'text-amber-700' }}">
                                    {{ $employee->user ? 'Sudah Aktif (Reset akan mengganti sandi)' : 'Belum Dibuat (Akan dibuat otomatis)' }}
                                </span>
                            </div>
                            @if ($employee->user?->password_sent_at)
                                <div class="flex justify-between">
                                    <span class="text-slate-500">Terakhir Dikirim</span>
                                    <span class="font-mono text-slate-600">{{ $employee->user->password_sent_at->format('d M Y, H:i') }}</span>
                                </div>
                            @endif
                        </div>

                        @error('email')
                            <div class="rounded-lg border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs text-red-700">{{ $message }}</div>
                        @enderror

                        @if ($generatedCredentials)
                            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 space-y-2 text-xs">
                                <div class="flex items-center gap-2 text-emerald-800 font-semibold">
                                    <x-lucide-check-circle-2 class="w-4 h-4" />
                                    <span>{{ $generatedCredentials['email_sent'] ? 'Kata sandi otomatis berhasil dikirim ke email karyawan!' : 'Kata sandi otomatis berhasil dibuat!' }}</span>
                                </div>
                                <div class="rounded-lg bg-white border border-emerald-200 p-3 font-mono space-y-1 text-slate-800">
                                    <p>NIK Login : <strong>{{ $generatedCredentials['nik_login'] }}</strong></p>
                                    <p>Password  : <strong class="text-blue-700 text-sm">{{ $generatedCredentials['plain_password'] }}</strong></p>
                                    @if ($generatedCredentials['email_sent'])
                                        <p class="text-[11px] text-slate-500 font-sans pt-1">Terkirim ke: {{ $generatedCredentials['recipient_email'] }} (tampil satu kali untuk verifikasi HRD).</p>
                                    @endif
                                </div>
                            </div>
                        @else
                            <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                                <input type="checkbox" wire:model="send_credentials_email" class="rounded border-slate-300" @disabled(empty($employee->email))>
                                <span>Kirim kata sandi sementara langsung ke email karyawan ({{ $employee->email ?? 'email kosong' }})</span>
                            </label>
                        @endif

                        <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                            <button type="button" wire:click="$set('showCredentialsModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Tutup</button>
                            <button type="button" wire:click="sendAutoGeneratedPassword" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">
                                <x-lucide-send class="w-4 h-4" />
                                <span>{{ $generatedCredentials ? 'Generate Ulang & Kirim' : 'Generate Password & Kirim' }}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    @endif
</div>
