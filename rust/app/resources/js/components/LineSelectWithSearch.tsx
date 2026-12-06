import { useMemo, useState } from 'react';

export interface SearchableLineOption {
    id: number;
    code: string;
    name: string;
    active_employees_count: number;
}

interface LineSelectWithSearchProps {
    options: SearchableLineOption[];
    value: string;
    onChange: (nextDepartmentId: string) => void;
    required?: boolean;
    label?: string;
    placeholder?: string;
}

export default function LineSelectWithSearch({
    options,
    value,
    onChange,
    required = true,
    label = 'Line / Departemen *',
    placeholder = 'Cari line (mis. L04, Cutting, Packing)...',
}: LineSelectWithSearchProps) {
    const [query, setQuery] = useState('');

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        if (!q) return options;
        return options.filter(
            (d) => d.name.toLowerCase().includes(q) || d.code.toLowerCase().includes(q),
        );
    }, [options, query]);

    // Ensure the currently selected option stays visible if search hasn't matched anything else
    const displayedOptions = useMemo(() => {
        if (!value || filtered.some((d) => String(d.id) === value)) {
            return filtered;
        }
        const selected = options.find((d) => String(d.id) === value);
        return selected ? [selected, ...filtered] : filtered;
    }, [filtered, options, value]);

    function handleSearchChange(nextQuery: string) {
        setQuery(nextQuery);
        const q = nextQuery.trim().toLowerCase();
        if (!q) return;
        const matches = options.filter(
            (d) => d.name.toLowerCase().includes(q) || d.code.toLowerCase().includes(q),
        );
        if (matches.length > 0 && !matches.some((d) => String(d.id) === value)) {
            onChange(String(matches[0].id));
        }
    }

    return (
        <div>
            <div className="flex items-center justify-between gap-2 mb-1">
                <label className="block font-medium text-slate-800">{label}</label>
                <span className="text-[10px] font-mono text-slate-500">
                    {query.trim()
                        ? `${filtered.length} / ${options.length} line`
                        : `${options.length} line aktif`}
                </span>
            </div>
            <div className="space-y-1.5">
                <div className="relative">
                    <input
                        type="text"
                        value={query}
                        onChange={(e) => handleSearchChange(e.target.value)}
                        placeholder={placeholder}
                        className="w-full rounded-lg border border-slate-300 bg-slate-50/70 px-3 py-1.5 pr-7 text-xs text-slate-800 placeholder:text-slate-400 focus:bg-white"
                    />
                    {query && (
                        <button
                            type="button"
                            onClick={() => setQuery('')}
                            title="Bersihkan pencarian"
                            className="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 text-xs cursor-pointer"
                        >
                            ✕
                        </button>
                    )}
                </div>
                <select
                    required={required}
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white"
                >
                    <option value="">-- Pilih Line Produksi --</option>
                    {displayedOptions.map((d) => (
                        <option key={d.id} value={d.id}>
                            {d.name} ({d.code}
                            {d.active_employees_count > 0
                                ? ` · ${d.active_employees_count} org`
                                : ''}
                            )
                        </option>
                    ))}
                </select>
                {query.trim() && filtered.length === 0 && (
                    <p className="text-[10px] text-amber-700">
                        Tidak ada line aktif yang cocok dengan &ldquo;{query}&rdquo;.
                    </p>
                )}
            </div>
        </div>
    );
}
