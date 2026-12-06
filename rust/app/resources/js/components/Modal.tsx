import { X } from 'lucide-react';
import { type ReactNode, useEffect, useId, useRef } from 'react';
import { createPortal } from 'react-dom';

export type ModalSize = 'sm' | 'md' | 'lg' | 'xl' | '2xl';
export type ModalTone = 'default' | 'warning' | 'danger';

export interface ModalProps {
    open: boolean;
    onClose: () => void;
    title: ReactNode;
    subtitle?: ReactNode;
    size?: ModalSize;
    tone?: ModalTone;
    preventClose?: boolean;
    footer?: ReactNode;
    children: ReactNode;
}

const SIZE_CLASSES: Record<ModalSize, string> = {
    sm: 'max-w-md',
    md: 'max-w-lg',
    lg: 'max-w-2xl',
    xl: 'max-w-3xl',
    '2xl': 'max-w-4xl',
};

const TONE_ACCENT: Record<ModalTone, string> = {
    default: 'bg-[#1E4D8C]',
    warning: 'bg-amber-600',
    danger: 'bg-red-600',
};

const FOCUSABLE_SELECTOR = [
    'a[href]',
    'area[href]',
    'button:not([disabled])',
    'input:not([disabled]):not([type="hidden"])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    'iframe',
    '[tabindex]:not([tabindex="-1"])',
    '[contenteditable="true"]',
].join(',');

let activeModalCount = 0;

function lockBodyScroll() {
    if (activeModalCount === 0) {
        document.body.dataset.epmsPrevOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
    }
    activeModalCount += 1;
}

function unlockBodyScroll() {
    activeModalCount = Math.max(0, activeModalCount - 1);
    if (activeModalCount === 0) {
        document.body.style.overflow = document.body.dataset.epmsPrevOverflow ?? '';
        delete document.body.dataset.epmsPrevOverflow;
    }
}

export default function Modal({
    open,
    onClose,
    title,
    subtitle,
    size = 'md',
    tone = 'default',
    preventClose = false,
    footer,
    children,
}: ModalProps) {
    const titleId = useId();
    const subtitleId = useId();
    const panelRef = useRef<HTMLDivElement>(null);
    const mouseDownOnBackdropRef = useRef(false);
    const onCloseRef = useRef(onClose);
    const preventCloseRef = useRef(preventClose);

    useEffect(() => {
        onCloseRef.current = onClose;
        preventCloseRef.current = preventClose;
    }, [onClose, preventClose]);

    useEffect(() => {
        if (!open) return;

        const opener =
            document.activeElement instanceof HTMLElement ? document.activeElement : null;

        lockBodyScroll();

        // Move focus inside dialog on open (prefer first non-close interactive control if form exists)
        const rafId = window.requestAnimationFrame(() => {
            const panel = panelRef.current;
            if (!panel) return;
            const focusables = Array.from(panel.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR));
            const bodyFirst = focusables.find((el) => el.dataset.modalClose !== 'true');
            (bodyFirst ?? focusables[0] ?? panel).focus({ preventScroll: true });
        });

        function handleKeyDown(e: KeyboardEvent) {
            if (e.key === 'Escape') {
                if (!preventCloseRef.current) {
                    e.preventDefault();
                    e.stopPropagation();
                    onCloseRef.current();
                }
                return;
            }

            if (e.key !== 'Tab') return;
            const panel = panelRef.current;
            if (!panel) return;

            const focusables = Array.from(
                panel.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR),
            ).filter((el) => el.offsetParent !== null);

            if (focusables.length === 0) {
                e.preventDefault();
                panel.focus();
                return;
            }

            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            const current = document.activeElement;

            if (e.shiftKey) {
                if (current === first || !panel.contains(current)) {
                    e.preventDefault();
                    last.focus();
                }
            } else if (current === last || !panel.contains(current)) {
                e.preventDefault();
                first.focus();
            }
        }

        document.addEventListener('keydown', handleKeyDown, true);

        return () => {
            window.cancelAnimationFrame(rafId);
            document.removeEventListener('keydown', handleKeyDown, true);
            unlockBodyScroll();
            if (opener && opener.isConnected) {
                opener.focus({ preventScroll: true });
            }
        };
    }, [open]);

    if (!open || typeof document === 'undefined') {
        return null;
    }

    return createPortal(
        <div
            className="epms-backdrop fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-slate-950/45 backdrop-blur-[2px] p-0 sm:p-4"
            onMouseDown={(e) => {
                mouseDownOnBackdropRef.current = e.target === e.currentTarget;
            }}
            onClick={(e) => {
                if (
                    mouseDownOnBackdropRef.current &&
                    e.target === e.currentTarget &&
                    !preventClose
                ) {
                    onClose();
                }
                mouseDownOnBackdropRef.current = false;
            }}
        >
            <div
                ref={panelRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                aria-describedby={subtitle ? subtitleId : undefined}
                tabIndex={-1}
                className={`epms-modal-panel relative flex w-full ${SIZE_CLASSES[size]} max-h-[92vh] sm:max-h-[min(88vh,820px)] flex-col overflow-hidden rounded-t-2xl sm:rounded-xl bg-white text-slate-900 outline-none`}
            >
                {/* Top tone hairline */}
                <div className={`h-[3px] w-full shrink-0 ${TONE_ACCENT[tone]}`} aria-hidden="true" />

                {/* Sticky Header */}
                <div className="flex items-start justify-between gap-4 border-b border-[#E4E7EC] bg-white px-5 py-4 shrink-0">
                    <div className="min-w-0">
                        <h2
                            id={titleId}
                            className="text-[15px] sm:text-base font-semibold tracking-[-0.01em] text-slate-900 leading-snug"
                        >
                            {title}
                        </h2>
                        {subtitle && (
                            <p
                                id={subtitleId}
                                className="mt-1 text-xs text-slate-500 leading-relaxed"
                            >
                                {subtitle}
                            </p>
                        )}
                    </div>
                    <button
                        type="button"
                        data-modal-close="true"
                        disabled={preventClose}
                        onClick={onClose}
                        aria-label="Tutup dialog"
                        title="Tutup (Esc)"
                        className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-transparent text-slate-400 transition-colors hover:border-slate-200 hover:bg-slate-100 hover:text-slate-700 cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
                    >
                        <X className="h-4 w-4" aria-hidden="true" />
                    </button>
                </div>

                {/* Scrollable Body */}
                <div className="epms-modal-body epms-scroll-thin flex-1 overflow-y-auto px-5 py-4">
                    {children}
                </div>

                {/* Optional Sticky Footer */}
                {footer && (
                    <div className="flex items-center justify-end gap-2 border-t border-[#E4E7EC] bg-[#F8FAFC] px-5 py-3.5 shrink-0">
                        {footer}
                    </div>
                )}
            </div>
        </div>,
        document.body,
    );
}
