import { useEffect, useRef } from 'react';

/**
 * Debounced live-search trigger for Inertia pages.
 * Automatically fires `onSearch(value)` after `delayMs` whenever the user types,
 * skipping the initial mount and any programmatic sync where `value === serverValue`.
 */
export function useLiveSearch(
    value: string,
    serverValue: string,
    onSearch: (nextValue: string) => void,
    delayMs = 300,
) {
    const onSearchRef = useRef(onSearch);
    useEffect(() => {
        onSearchRef.current = onSearch;
    }, [onSearch]);

    const firstRender = useRef(true);
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        if (value.trim() === (serverValue ?? '').trim()) {
            return;
        }
        const timer = window.setTimeout(() => {
            onSearchRef.current(value);
        }, delayMs);
        return () => window.clearTimeout(timer);
    }, [value, serverValue, delayMs]);
}
