import { ChangeEvent, useEffect, useRef, useState } from 'react';
import { ddMmYyyyToIso, isoToDdMmYyyy } from '../lib/dateFormat';

interface DateInputDdMmYyyyProps {
    /** ISO value `YYYY-MM-DD` */
    value: string;
    /** Emits valid ISO `YYYY-MM-DD` */
    onChange: (isoDate: string) => void;
    required?: boolean;
    className?: string;
    id?: string;
    ariaLabel?: string;
}

/**
 * Date input that always displays and accepts `dd/mm/yyyy` regardless of browser OS locale,
 * paired with a native calendar picker button that keeps the input synchronized in `dd/mm/yyyy`.
 */
export default function DateInputDdMmYyyy({
    value,
    onChange,
    required,
    className = '',
    id,
    ariaLabel,
}: DateInputDdMmYyyyProps) {
    const [text, setText] = useState(() => isoToDdMmYyyy(value));
    const [invalid, setInvalid] = useState(false);
    const textInputRef = useRef<HTMLInputElement | null>(null);
    const hiddenDateRef = useRef<HTMLInputElement | null>(null);

    useEffect(() => {
        setText(isoToDdMmYyyy(value));
        setInvalid(false);
        textInputRef.current?.setCustomValidity('');
    }, [value]);

    function handleTextChange(e: ChangeEvent<HTMLInputElement>) {
        const raw = e.target.value;
        // Strip non-digits and auto-format `dd/mm/yyyy` when typing forward
        const digits = raw.replace(/\D/g, '').slice(0, 8);
        let formatted = digits;
        if (digits.length > 4) {
            formatted = `${digits.slice(0, 2)}/${digits.slice(2, 4)}/${digits.slice(4)}`;
        } else if (digits.length > 2) {
            formatted = `${digits.slice(0, 2)}/${digits.slice(2)}`;
        }
        setText(formatted);

        if (formatted.length === 0) {
            setInvalid(false);
            e.target.setCustomValidity('');
            if (!required && value !== '') {
                onChange('');
            }
        } else if (formatted.length === 10) {
            const iso = ddMmYyyyToIso(formatted);
            if (iso) {
                setInvalid(false);
                e.target.setCustomValidity('');
                onChange(iso);
            } else {
                setInvalid(true);
                e.target.setCustomValidity('Format tanggal tidak valid (gunakan dd/mm/yyyy).');
            }
        } else {
            setInvalid(true);
            e.target.setCustomValidity('Lengkapi tanggal dalam format dd/mm/yyyy.');
        }
    }

    function handleBlur() {
        if (!text.trim()) {
            if (!required) {
                setInvalid(false);
                textInputRef.current?.setCustomValidity('');
                if (value !== '') onChange('');
                return;
            }
            setText(isoToDdMmYyyy(value));
            setInvalid(false);
            textInputRef.current?.setCustomValidity('');
            return;
        }
        const iso = ddMmYyyyToIso(text);
        if (iso) {
            setInvalid(false);
            textInputRef.current?.setCustomValidity('');
            if (iso !== value) onChange(iso);
        } else {
            setText(isoToDdMmYyyy(value));
            setInvalid(false);
            textInputRef.current?.setCustomValidity('');
        }
    }

    function openPicker() {
        const el = hiddenDateRef.current;
        if (!el) return;
        const withPicker = el as HTMLInputElement & { showPicker?: () => void };
        if (typeof withPicker.showPicker === 'function') {
            withPicker.showPicker();
        } else {
            el.focus();
            el.click();
        }
    }

    return (
        <div className="relative flex items-center">
            <input
                ref={textInputRef}
                id={id}
                type="text"
                inputMode="numeric"
                required={required}
                maxLength={10}
                placeholder="dd/mm/yyyy"
                aria-label={ariaLabel}
                value={text}
                onChange={handleTextChange}
                onBlur={handleBlur}
                className={`w-full rounded-lg border px-3 py-1.5 pr-9 font-mono text-xs bg-white ${
                    invalid
                        ? 'border-red-400 text-red-700 focus:outline-red-500'
                        : 'border-slate-300 text-slate-900'
                } ${className}`}
            />
            <button
                type="button"
                tabIndex={-1}
                onClick={openPicker}
                title="Pilih tanggal dari kalender (format dd/mm/yyyy)"
                className="absolute right-2 flex h-6 w-6 items-center justify-center rounded text-slate-500 hover:bg-slate-100 hover:text-[#1E4D8C] cursor-pointer"
            >
                <svg
                    className="h-4 w-4"
                    fill="none"
                    viewBox="0 0 24 24"
                    stroke="currentColor"
                    strokeWidth={1.8}
                >
                    <path
                        strokeLinecap="round"
                        strokeLinejoin="round"
                        d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"
                    />
                </svg>
            </button>
            <input
                ref={hiddenDateRef}
                type="date"
                tabIndex={-1}
                aria-hidden="true"
                value={value}
                onChange={(e) => {
                    if (e.target.value) {
                        onChange(e.target.value);
                    }
                }}
                className="pointer-events-none absolute right-2 top-1/2 h-0 w-0 opacity-0"
            />
        </div>
    );
}
