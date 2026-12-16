import { router, usePage } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, Info, X, XCircle } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';

type ToastTone = 'success' | 'error' | 'warning' | 'info';

interface ToastItem {
    id: number;
    tone: ToastTone;
    title: string;
    message: string;
}

const TONE_STYLES: Record<
    ToastTone,
    { container: string; iconColor: string; titleColor: string; Icon: typeof CheckCircle2 }
> = {
    success: {
        container: 'border-emerald-200 bg-white/95 text-slate-800 shadow-lg shadow-emerald-950/10',
        iconColor: 'text-emerald-600',
        titleColor: 'text-emerald-800',
        Icon: CheckCircle2,
    },
    error: {
        container: 'border-red-200 bg-white/95 text-slate-800 shadow-lg shadow-red-950/10',
        iconColor: 'text-red-600',
        titleColor: 'text-red-800',
        Icon: XCircle,
    },
    warning: {
        container: 'border-amber-200 bg-white/95 text-slate-800 shadow-lg shadow-amber-950/10',
        iconColor: 'text-amber-600',
        titleColor: 'text-amber-800',
        Icon: AlertTriangle,
    },
    info: {
        container: 'border-blue-200 bg-white/95 text-slate-800 shadow-lg shadow-blue-950/10',
        iconColor: 'text-[#1E4D8C]',
        titleColor: 'text-[#1E4D8C]',
        Icon: Info,
    },
};

export default function GlobalToast() {
    const page = usePage();
    const [items, setItems] = useState<ToastItem[]>([]);
    const seqRef = useRef(1);
    const timersRef = useRef<Map<number, number>>(new Map());
    const lastKeyRef = useRef<string>('');
    const [visitTick, setVisitTick] = useState(0);

    useEffect(() => {
        return router.on('navigate', () => {
            setVisitTick((n) => n + 1);
        });
    }, []);

    const dismiss = useCallback((id: number) => {
        const t = timersRef.current.get(id);
        if (t !== undefined) {
            window.clearTimeout(t);
            timersRef.current.delete(id);
        }
        setItems((prev) => prev.filter((item) => item.id !== id));
    }, []);

    const pushToast = useCallback(
        (tone: ToastTone, title: string, message: string) => {
            const id = seqRef.current++;
            setItems((prev) => [...prev.slice(-3), { id, tone, title, message }]);
            const ttl = tone === 'error' ? 7000 : 4800;
            const timer = window.setTimeout(() => dismiss(id), ttl);
            timersRef.current.set(id, timer);
        },
        [dismiss],
    );

    const flash = (
        (page as { flash?: Record<string, unknown> }).flash ??
        ((page.props as Record<string, unknown>).flash as Record<string, unknown> | undefined) ??
        {}
    ) as Record<string, unknown>;

    const errors = (page.props.errors ?? {}) as Record<string, string | string[] | undefined>;
    const flashToast = typeof flash.toast === 'string' && flash.toast.trim() ? flash.toast.trim() : null;
    const flashSuccess = typeof flash.success === 'string' && flash.success.trim() ? flash.success.trim() : null;
    const flashError = typeof flash.error === 'string' && flash.error.trim() ? flash.error.trim() : null;
    const flashWarning = typeof flash.warning === 'string' && flash.warning.trim() ? flash.warning.trim() : null;

    const firstError = (() => {
        for (const val of Object.values(errors)) {
            if (typeof val === 'string' && val.trim()) return val.trim();
            if (Array.isArray(val) && typeof val[0] === 'string' && val[0].trim()) return val[0].trim();
        }
        return null;
    })();

    useEffect(() => {
        const key = JSON.stringify([visitTick, page.url, flashToast, flashSuccess, flashError, flashWarning, firstError]);
        if (key === lastKeyRef.current) return;
        lastKeyRef.current = key;

        if (flashToast) pushToast('success', 'Berhasil', flashToast);
        if (flashSuccess && flashSuccess !== flashToast) pushToast('success', 'Berhasil', flashSuccess);
        if (flashWarning) pushToast('warning', 'Perhatian', flashWarning);
        if (flashError) pushToast('error', 'Gagal', flashError);
        if (firstError && firstError !== flashError) {
            const count = Object.keys(errors).length;
            const extra = count > 1 ? ` (+${count - 1} error lain)` : '';
            pushToast('error', 'Validasi Gagal', `${firstError}${extra}`);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [visitTick, page.url, flashToast, flashSuccess, flashError, flashWarning, firstError]);

    useEffect(() => {
        const timers = timersRef.current;
        return () => {
            timers.forEach((t) => window.clearTimeout(t));
            timers.clear();
        };
    }, []);

    if (items.length === 0 || typeof document === 'undefined') return null;

    return createPortal(
        <div
            aria-live="polite"
            aria-atomic="false"
            className="pointer-events-none fixed right-4 top-4 z-[9999] flex w-[min(24rem,calc(100vw-2rem))] flex-col gap-2.5"
        >
            {items.map((item) => {
                const style = TONE_STYLES[item.tone];
                const Icon = style.Icon;
                return (
                    <div
                        key={item.id}
                        role={item.tone === 'error' ? 'alert' : 'status'}
                        className={`pointer-events-auto flex items-start gap-2.5 rounded-xl border px-3.5 py-3 backdrop-blur-md transition-all ${style.container}`}
                    >
                        <Icon className={`mt-0.5 h-4 w-4 shrink-0 ${style.iconColor}`} aria-hidden="true" />
                        <div className="min-w-0 flex-1">
                            <p className={`text-[11px] font-bold uppercase tracking-wider ${style.titleColor}`}>
                                {item.title}
                            </p>
                            <p className="mt-0.5 text-xs leading-relaxed text-slate-700 break-words">
                                {item.message}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={() => dismiss(item.id)}
                            aria-label="Tutup notifikasi"
                            className="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-md text-slate-400 hover:bg-slate-100 hover:text-slate-700 cursor-pointer"
                        >
                            <X className="h-3.5 w-3.5" aria-hidden="true" />
                        </button>
                    </div>
                );
            })}
        </div>,
        document.body,
    );
}
