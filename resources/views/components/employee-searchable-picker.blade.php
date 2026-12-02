@props([
    'field',
    'label' => 'Karyawan',
    'required' => true,
    'disabled' => false,
    'selectedId' => '',
    'selectedLabel' => '',
    'suggestions' => collect(),
    'query' => '',
    'placeholder' => 'Ketik Nama atau NIK Karyawan (mis. 14106 / Budi)...',
    'optionalHint' => null,
])

<div>
    <label class="block text-xs font-medium text-slate-700 mb-1">
        {{ $label }}@if ($required) *@endif
    </label>

    @if ($selectedId !== '')
        <div class="flex items-center justify-between gap-2 rounded-lg border {{ $disabled ? 'border-slate-200 bg-slate-50' : 'border-emerald-300 bg-emerald-50/70' }} px-3 py-2 text-sm">
            <div class="min-w-0">
                <p class="font-medium text-slate-900 truncate">{{ $selectedLabel !== '' ? $selectedLabel : 'Karyawan #'.$selectedId }}</p>
            </div>
            @if (! $disabled)
                <button
                    type="button"
                    wire:click="clearPickedEmployee('{{ $field }}')"
                    class="inline-flex items-center gap-1 rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer shrink-0"
                >
                    <x-lucide-x class="w-3 h-3" /> Ganti
                </button>
            @endif
        </div>
    @else
        <div class="space-y-1.5">
            <div class="flex items-center rounded-lg border border-slate-300 bg-white px-3 focus-within:border-slate-900 focus-within:ring-1 focus-within:ring-slate-900/15">
                <x-lucide-search class="w-4 h-4 text-slate-400 mr-2 shrink-0" />
                <input
                    type="text"
                    wire:model.live.debounce.200ms="employeePickerQuery"
                    placeholder="{{ $placeholder }}"
                    autocomplete="off"
                    class="w-full py-2 text-sm bg-transparent border-0 focus:outline-none"
                >
            </div>

            <div class="max-h-44 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100 bg-white">
                @forelse ($suggestions as $e)
                    <button
                        type="button"
                        wire:click="pickEmployee('{{ $field }}', {{ $e->id }})"
                        class="w-full px-3 py-2 text-left hover:bg-slate-50 transition flex items-center justify-between gap-2 cursor-pointer"
                    >
                        <div class="min-w-0">
                            <p class="text-xs font-medium text-slate-900 truncate">{{ $e->full_name }}</p>
                            <p class="text-[11px] text-slate-500 truncate">{{ $e->department?->name ?? '—' }}@if ($e->position) · {{ $e->position->name }}@endif</p>
                        </div>
                        <span class="font-mono text-xs font-semibold text-slate-700 bg-slate-100 px-2 py-0.5 rounded shrink-0">{{ $e->employee_code }}</span>
                    </button>
                @empty
                    <div class="px-3 py-3 text-center text-xs text-slate-500">
                        Tidak ada karyawan cocok untuk "<span class="font-medium text-slate-700">{{ $query }}</span>".
                    </div>
                @endforelse
            </div>

            <p class="text-[11px] text-slate-500">
                @if ($optionalHint)
                    {{ $optionalHint }}
                @else
                    Ketik angka NIK (contoh: <span class="font-mono">14106</span>) atau nama karyawan, lalu klik nama pada daftar.
                @endif
            </p>
        </div>
    @endif

    @error($field)
        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
    @enderror
</div>
