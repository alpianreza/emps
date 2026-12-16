import { useEffect, useMemo, useState } from 'react';

interface StyleDropdownProps {
    value: string;
    onChange: (nextStyle: string) => void;
    styles: string[];
    syncedStyle?: string | null;
    syncSource?: string | null;
    currentModule: 'production' | 'qc';
    label?: string;
}

const NEW_STYLE_SENTINEL = '__NEW_STYLE__';

export default function StyleDropdown({
    value,
    onChange,
    styles,
    syncedStyle,
    syncSource,
    currentModule,
    label = 'Kode Style / Model',
}: StyleDropdownProps) {
    const normalizedVal = value.trim().toUpperCase();

    const options = useMemo(() => {
        const set = new Set<string>();
        for (const s of styles) {
            const clean = s.trim().toUpperCase();
            if (clean) set.add(clean);
        }
        const cleanSync = syncedStyle?.trim().toUpperCase();
        if (cleanSync) set.add(cleanSync);
        return Array.from(set).sort();
    }, [styles, syncedStyle]);

    const [customMode, setCustomMode] = useState(
        () => Boolean(normalizedVal && !options.includes(normalizedVal)),
    );

    useEffect(() => {
        if (!normalizedVal) {
            return;
        }
        if (options.includes(normalizedVal)) {
            setCustomMode(false);
        } else {
            setCustomMode(true);
        }
    }, [normalizedVal, options]);

    const isSyncedFromOther =
        Boolean(syncedStyle) &&
        normalizedVal === syncedStyle?.trim().toUpperCase() &&
        ((currentModule === 'production' && syncSource === 'qc') ||
            (currentModule === 'qc' && syncSource === 'production'));

    const isSyncedSameModule =
        Boolean(syncedStyle) &&
        normalizedVal === syncedStyle?.trim().toUpperCase() &&
        ((currentModule === 'production' && syncSource === 'production') ||
            (currentModule === 'qc' && syncSource === 'qc'));

    return (
        <div>
            <div className="flex flex-wrap items-center justify-between gap-1 mb-1">
                <label className="block font-medium text-slate-800">{label}</label>
                {isSyncedFromOther ? (
                    <span className="rounded-full bg-emerald-50 border border-emerald-200 px-2 py-0.5 text-[10px] font-semibold text-emerald-800">
                        ✓ Tersinkron dari {currentModule === 'production' ? 'QC' : 'Produksi'}
                    </span>
                ) : isSyncedSameModule ? (
                    <span className="rounded-full bg-[#EEF4FC] border border-[#C7DCF5] px-2 py-0.5 text-[10px] font-semibold text-[#1E4D8C]">
                        ✓ Style tgl ini
                    </span>
                ) : null}
            </div>

            {!customMode ? (
                <select
                    value={options.includes(normalizedVal) ? normalizedVal : ''}
                    onChange={(e) => {
                        const picked = e.target.value;
                        if (picked === NEW_STYLE_SENTINEL) {
                            setCustomMode(true);
                            onChange('');
                        } else {
                            onChange(picked);
                        }
                    }}
                    className={`w-full rounded-lg border px-3 py-1.5 font-mono text-xs bg-white ${
                        isSyncedFromOther
                            ? 'border-emerald-300 bg-emerald-50/40 text-emerald-950 font-semibold'
                            : 'border-slate-300 text-slate-900'
                    }`}
                >
                    <option value="">-- Pilih Style Tersimpan (Opsional) --</option>
                    {options.map((st) => (
                        <option key={st} value={st}>
                            {st}
                        </option>
                    ))}
                    <option value={NEW_STYLE_SENTINEL}>+ Tambah / Ketik Style Baru...</option>
                </select>
            ) : (
                <div className="space-y-1">
                    <div className="flex gap-1.5">
                        <input
                            type="text"
                            autoFocus
                            value={value}
                            onChange={(e) => onChange(e.target.value.toUpperCase())}
                            placeholder="Ketik kode style baru (otomatis tersimpan)"
                            className="w-full rounded-lg border border-[#1E4D8C] px-3 py-1.5 font-mono text-xs uppercase bg-white"
                        />
                        <button
                            type="button"
                            onClick={() => {
                                setCustomMode(false);
                                if (!options.includes(normalizedVal)) {
                                    onChange(syncedStyle?.trim().toUpperCase() ?? '');
                                }
                            }}
                            className="shrink-0 rounded-lg border border-slate-300 bg-slate-50 px-2.5 py-1.5 text-[11px] font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                        >
                            Daftar
                        </button>
                    </div>
                    <p className="text-[10px] text-slate-500">
                        Style baru akan otomatis tersimpan ke database &amp; tersinkron ke{' '}
                        {currentModule === 'production' ? 'QC' : 'Produksi'}.
                    </p>
                </div>
            )}
        </div>
    );
}
