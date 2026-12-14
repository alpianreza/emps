import { type ReactNode, useCallback, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';

export interface InfoTooltipProps {
    text: ReactNode;
    label?: string;
    className?: string;
    wide?: boolean;
}

/**
 * Compact circular `!` icon button that reveals concise contextual help on hover,
 * focus, or click/tap without cluttering the page layout.
 */
export default function InfoTooltip({
    text,
    label = 'Informasi',
    className = '',
    wide = false,
}: InfoTooltipProps) {
    const [open, setOpen] = useState(false);
    const [pos, setPos] = useState<{ top: number; left: number; above: boolean } | null>(null);
    const btnRef = useRef<HTMLButtonElement>(null);
    const popRef = useRef<HTMLDivElement>(null);
    const closeTimerRef = useRef<number | null>(null);
    const tipId = useId();

    const clearCloseTimer = useCallback(() => {
        if (closeTimerRef.current !== null) {
            window.clearTimeout(closeTimerRef.current);
            closeTimerRef.current = null;
        }
    }, []);

    const scheduleClose = useCallback(() => {
        clearCloseTimer();
        closeTimerRef.current = window.setTimeout(() => {
            setOpen(false);
        }, 120);
    }, [clearCloseTimer]);

    const updatePosition = useCallback(() => {
        const btn = btnRef.current;
        if (!btn) return;
        const rect = btn.getBoundingClientRect();
        const maxWidth = wide ? 360 : 288;
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const estHeight = popRef.current?.offsetHeight ?? 96;

        const spaceBelow = vh - rect.bottom;
        const above = spaceBelow < estHeight + 16 && rect.top > estHeight + 16;
        const top = above ? rect.top - 8 : rect.bottom + 8;

        let left = rect.left + rect.width / 2 - maxWidth / 2;
        if (left < 12) left = 12;
        if (left + maxWidth > vw - 12) left = Math.max(12, vw - maxWidth - 12);

        setPos({ top, left, above });
    }, [wide]);

    useLayoutEffect(() => {
        if (!open) return;
        updatePosition();
    }, [open, updatePosition]);

    useEffect(() => {
        if (!open) return;
        const onDocClick = (e: MouseEvent) => {
            const target = e.target as Node;
            if (btnRef.current?.contains(target) || popRef.current?.contains(target)) return;
            setOpen(false);
        };
        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setOpen(false);
        };
        const onScrollOrResize = () => updatePosition();

        document.addEventListener('mousedown', onDocClick);
        document.addEventListener('keydown', onKeyDown);
        window.addEventListener('scroll', onScrollOrResize, true);
        window.addEventListener('resize', onScrollOrResize);
        return () => {
            document.removeEventListener('mousedown', onDocClick);
            document.removeEventListener('keydown', onKeyDown);
            window.removeEventListener('scroll', onScrollOrResize, true);
            window.removeEventListener('resize', onScrollOrResize);
        };
    }, [open, updatePosition]);

    useEffect(() => clearCloseTimer, [clearCloseTimer]);

    if (!text) return null;

    return (
        <span className={`inline-flex items-center align-middle ${className}`}>
            <button
                ref={btnRef}
                type="button"
                aria-label={label}
                aria-expanded={open}
                aria-describedby={open ? tipId : undefined}
                onMouseEnter={() => {
                    clearCloseTimer();
                    setOpen(true);
                }}
                onMouseLeave={scheduleClose}
                onFocus={() => {
                    clearCloseTimer();
                    setOpen(true);
                }}
                onBlur={scheduleClose}
                onClick={(e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    clearCloseTimer();
                    setOpen((prev) => !prev);
                }}
                className="inline-flex h-4 w-4 shrink-0 items-center justify-center rounded-full border border-slate-300 bg-slate-50 text-[10px] font-bold leading-none text-slate-500 transition-colors hover:border-[#1E4D8C] hover:bg-[#EEF4FC] hover:text-[#1E4D8C] focus:border-[#1E4D8C] focus:bg-[#EEF4FC] focus:text-[#1E4D8C] focus:outline-none cursor-help"
            >
                !
            </button>

            {open &&
                pos &&
                typeof document !== 'undefined' &&
                createPortal(
                    <div
                        ref={popRef}
                        id={tipId}
                        role="tooltip"
                        onMouseEnter={clearCloseTimer}
                        onMouseLeave={scheduleClose}
                        style={{
                            position: 'fixed',
                            top: pos.top,
                            left: pos.left,
                            transform: pos.above ? 'translateY(-100%)' : undefined,
                            width: 'max-content',
                            maxWidth: wide ? 360 : 288,
                        }}
                        className="z-[200] rounded-lg border border-slate-700/80 bg-slate-900 px-3 py-2 text-[11px] font-normal leading-relaxed text-slate-100 shadow-lg"
                    >
                        {text}
                    </div>,
                    document.body,
                )}
        </span>
    );
}
