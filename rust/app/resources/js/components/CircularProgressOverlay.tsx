import { createPortal } from 'react-dom';

export interface CircularProgressOverlayProps {
    open: boolean;
    percent: number;
    title: string;
    subtitle?: string;
    processed?: number;
    total?: number;
    complete?: number;
    pending?: number;
    currentItem?: string | null;
    indeterminate?: boolean;
}

export default function CircularProgressOverlay({
    open,
    percent,
    title,
    subtitle,
    processed,
    total,
    complete,
    pending,
    currentItem,
    indeterminate = false,
}: CircularProgressOverlayProps) {
    if (!open || typeof document === 'undefined') return null;

    const clamped = Math.max(0, Math.min(100, Math.round(percent)));
    const size = 128;
    const stroke = 10;
    const radius = (size - stroke) / 2;
    const circumference = 2 * Math.PI * radius;
    const dashOffset = indeterminate
        ? circumference * 0.72
        : circumference * (1 - clamped / 100);

    return createPortal(
        <div
            role="dialog"
            aria-modal="true"
            aria-label={title}
            className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/50 backdrop-blur-[2px] p-4"
        >
            <div className="w-full max-w-sm rounded-2xl border border-slate-200 bg-white p-7 shadow-2xl text-center space-y-4">
                <div className="relative mx-auto flex h-32 w-32 items-center justify-center">
                    <svg
                        width={size}
                        height={size}
                        viewBox={`0 0 ${size} ${size}`}
                        className={indeterminate ? 'animate-spin' : '-rotate-90'}
                        aria-hidden="true"
                    >
                        <circle
                            cx={size / 2}
                            cy={size / 2}
                            r={radius}
                            fill="none"
                            stroke="#E2E8F0"
                            strokeWidth={stroke}
                        />
                        <circle
                            cx={size / 2}
                            cy={size / 2}
                            r={radius}
                            fill="none"
                            stroke="#1E4D8C"
                            strokeWidth={stroke}
                            strokeLinecap="round"
                            strokeDasharray={circumference}
                            strokeDashoffset={dashOffset}
                            style={{
                                transition: indeterminate
                                    ? undefined
                                    : 'stroke-dashoffset 240ms ease-out',
                            }}
                        />
                    </svg>
                    <div className="absolute inset-0 flex flex-col items-center justify-center">
                        <span className="text-2xl font-bold font-mono tabular-nums text-[#1E4D8C]">
                            {indeterminate ? '...' : `${clamped}%`}
                        </span>
                        {typeof processed === 'number' && typeof total === 'number' && total > 0 && (
                            <span className="mt-0.5 text-[11px] font-mono tabular-nums text-slate-500">
                                {processed} / {total}
                            </span>
                        )}
                    </div>
                </div>

                <div className="space-y-1">
                    <h3 className="text-sm font-semibold text-slate-900">{title}</h3>
                    {subtitle && (
                        <p className="text-xs text-slate-600">{subtitle}</p>
                    )}
                    {currentItem && (
                        <p className="text-[11px] font-mono text-slate-500 truncate">
                            {currentItem}
                        </p>
                    )}
                </div>

                {typeof complete === 'number' && typeof pending === 'number' && (
                    <div className="flex items-center justify-center gap-2 pt-1 text-[11px] font-medium">
                        <span className="rounded-full bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 text-emerald-700 font-mono tabular-nums">
                            Lengkap: {complete}
                        </span>
                        <span className="rounded-full bg-amber-50 border border-amber-200 px-2.5 py-0.5 text-amber-700 font-mono tabular-nums">
                            Menunggu: {pending}
                        </span>
                    </div>
                )}

                <p className="text-[10px] text-slate-400">
                    Mohon tunggu, jangan menutup halaman sampai proses selesai.
                </p>
            </div>
        </div>,
        document.body,
    );
}
