import { router } from '@inertiajs/react';
import { MONTH_OPTIONS_ID } from '../lib/dateFormat';

interface PeriodFilterBarProps {
    baseUrl: string;
    activeTab: string;
    periodScope: 'monthly' | 'yearly';
    month: string; // YYYY-MM
    year: number;
    availableYears: number[];
    periodLabel: string;
    extraParams?: Record<string, string | number | null | undefined>;
}

export default function PeriodFilterBar({
    baseUrl,
    activeTab,
    periodScope,
    month,
    year,
    availableYears,
    periodLabel,
    extraParams = {},
}: PeriodFilterBarProps) {
    const monthPart = month.slice(5, 7) || '01';

    function navigate(nextScope: 'monthly' | 'yearly', nextMonth: string, nextYear: number) {
        const params: Record<string, string | number> = {
            tab: activeTab,
            scope: nextScope,
            month: nextMonth,
            year: nextYear,
        };
        for (const [k, v] of Object.entries(extraParams)) {
            if (v !== null && v !== undefined && v !== '') {
                params[k] = v;
            }
        }
        router.get(baseUrl, params, { preserveState: true, preserveScroll: true });
    }

    return (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 shadow-xs text-xs">
            <div className="flex flex-wrap items-center gap-2.5">
                <div className="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5">
                    <button
                        type="button"
                        onClick={() => navigate('monthly', `${year}-${monthPart}`, year)}
                        className={`rounded-md px-2.5 py-1 text-xs font-medium transition cursor-pointer ${
                            periodScope === 'monthly'
                                ? 'bg-[#1E4D8C] text-white shadow-xs'
                                : 'text-slate-600 hover:text-slate-900'
                        }`}
                    >
                        Bulanan
                    </button>
                    <button
                        type="button"
                        onClick={() => navigate('yearly', `${year}-${monthPart}`, year)}
                        className={`rounded-md px-2.5 py-1 text-xs font-medium transition cursor-pointer ${
                            periodScope === 'yearly'
                                ? 'bg-[#1E4D8C] text-white shadow-xs'
                                : 'text-slate-600 hover:text-slate-900'
                        }`}
                    >
                        Tahunan
                    </button>
                </div>

                {periodScope === 'monthly' && (
                    <select
                        aria-label="Pilih Bulan"
                        value={monthPart}
                        onChange={(e) => navigate('monthly', `${year}-${e.target.value}`, year)}
                        className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-800"
                    >
                        {MONTH_OPTIONS_ID.map((m) => (
                            <option key={m.value} value={m.value}>
                                {m.label}
                            </option>
                        ))}
                    </select>
                )}

                <select
                    aria-label="Pilih Tahun"
                    value={year}
                    onChange={(e) => {
                        const y = Number(e.target.value);
                        navigate(periodScope, `${y}-${monthPart}`, y);
                    }}
                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-mono font-medium text-slate-800"
                >
                    {availableYears.map((y) => (
                        <option key={y} value={y}>
                            {y}
                        </option>
                    ))}
                </select>
            </div>

            <div className="flex items-center gap-1.5 text-[11px] text-slate-500">
                <span>Periode:</span>
                <span className="rounded-md bg-[#EEF4FC] px-2 py-0.5 font-semibold text-[#1E4D8C]">
                    {periodLabel}
                    {periodScope === 'yearly' ? ' (Jan – Des)' : ''}
                </span>
            </div>
        </div>
    );
}
