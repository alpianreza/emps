import { useEffect, useState } from 'react';

export interface PickerEmployee {
    id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    position_name: string | null;
}

interface EmployeePickerProps {
    value: number | null;
    selectedLabel?: string | null;
    onChange: (employeeId: number | null, label: string | null) => void;
    placeholder?: string;
    excludeId?: number | null;
}

/**
 * Reusable searchable Employee Picker querying `/employees/search` by Nama Lengkap
 * or NIK Karyawan (`employee_code`) — never exposes or queries KTP `nik`.
 */
export default function EmployeePicker({
    value,
    selectedLabel,
    onChange,
    placeholder = 'Ketik Nama atau NIK Karyawan...',
    excludeId = null,
}: EmployeePickerProps) {
    const [query, setQuery] = useState(selectedLabel ?? '');
    const [open, setOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const [options, setOptions] = useState<PickerEmployee[]>([]);

    useEffect(() => {
        setQuery(selectedLabel ?? '');
    }, [selectedLabel, value]);

    useEffect(() => {
        if (!open) return;
        const ctrl = new AbortController();
        const timer = setTimeout(async () => {
            setLoading(true);
            try {
                const params = new URLSearchParams({ q: query.trim(), limit: '15' });
                const res = await fetch(`/employees/search?${params.toString()}`, {
                    headers: { Accept: 'application/json' },
                    signal: ctrl.signal,
                });
                if (res.ok) {
                    const data: PickerEmployee[] = await res.json();
                    setOptions(
                        excludeId ? data.filter((item) => item.id !== excludeId) : data,
                    );
                }
            } catch {
                // ignore aborted or transient network errors
            } finally {
                if (!ctrl.signal.aborted) {
                    setLoading(false);
                }
            }
        }, 180);

        return () => {
            clearTimeout(timer);
            ctrl.abort();
        };
    }, [query, open, excludeId]);

    return (
        <div className="relative">
            <div className="flex items-center gap-1">
                <input
                    type="text"
                    value={query}
                    onFocus={() => setOpen(true)}
                    onBlur={() => setTimeout(() => setOpen(false), 180)}
                    onChange={(e) => {
                        const nextText = e.target.value;
                        setQuery(nextText);
                        setOpen(true);
                        if (value !== null && nextText !== (selectedLabel ?? '')) {
                            onChange(null, null);
                        }
                    }}
                    placeholder={placeholder}
                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white focus:border-indigo-500 focus:outline-none"
                />
                {value && (
                    <button
                        type="button"
                        onClick={() => {
                            setQuery('');
                            onChange(null, null);
                        }}
                        className="rounded-lg border border-slate-300 px-2 py-1.5 text-[11px] text-slate-600 hover:bg-slate-100 cursor-pointer"
                    >
                        Hapus
                    </button>
                )}
            </div>

            {open && (
                <div className="absolute z-50 mt-1 w-full rounded-lg border border-slate-200 bg-white shadow-lg max-h-52 overflow-y-auto">
                    {loading ? (
                        <p className="px-3 py-2 text-xs text-slate-500">Mencari karyawan...</p>
                    ) : options.length === 0 ? (
                        <p className="px-3 py-2 text-xs text-slate-500">
                            Tidak ditemukan karyawan aktif.
                        </p>
                    ) : (
                        options.map((emp) => {
                            const label = `${emp.full_name} (${emp.employee_code})`;
                            return (
                                <button
                                    key={emp.id}
                                    type="button"
                                    onMouseDown={(e) => {
                                        e.preventDefault();
                                        setQuery(label);
                                        onChange(emp.id, label);
                                        setOpen(false);
                                    }}
                                    className="w-full text-left px-3 py-2 text-xs hover:bg-indigo-50 border-b border-slate-100 last:border-0 cursor-pointer"
                                >
                                    <p className="font-semibold text-slate-900">
                                        {emp.full_name}{' '}
                                        <span className="font-mono text-indigo-700">
                                            ({emp.employee_code})
                                        </span>
                                    </p>
                                    <p className="text-[11px] text-slate-500">
                                        {emp.department_name}
                                        {emp.position_name ? ` · ${emp.position_name}` : ''}
                                    </p>
                                </button>
                            );
                        })
                    )}
                </div>
            )}
        </div>
    );
}
