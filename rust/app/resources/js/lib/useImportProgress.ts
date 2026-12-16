import { useCallback, useEffect, useRef, useState } from 'react';

interface JobProgressPayload {
    progress_key: string;
    total: number;
    processed: number;
    percent: number;
    current_employee: string | null;
    status: string;
    message: string;
}

export interface ImportProgressState {
    open: boolean;
    title: string;
    subtitle: string;
    percent: number;
    processed?: number;
    total?: number;
    currentItem: string | null;
}

/**
 * Reusable live circular progress controller for multipart Excel/CSV imports.
 * Combines real browser upload progress (0-25%) with server-side job polling
 * on `GET /jobs/progress/{key}` (25-100%) and smooth fallback progression.
 */
export function useImportProgress() {
    const [state, setState] = useState<ImportProgressState>({
        open: false,
        title: '',
        subtitle: '',
        percent: 0,
        currentItem: null,
    });

    const pollRef = useRef<number | null>(null);
    const trickleRef = useRef<number | null>(null);
    const abortRef = useRef<AbortController | null>(null);
    const inFlightRef = useRef(false);
    const hasServerPctRef = useRef(false);

    const stopTimers = useCallback(() => {
        if (pollRef.current !== null) {
            window.clearInterval(pollRef.current);
            pollRef.current = null;
        }
        if (trickleRef.current !== null) {
            window.clearInterval(trickleRef.current);
            trickleRef.current = null;
        }
        if (abortRef.current) {
            abortRef.current.abort();
            abortRef.current = null;
        }
        inFlightRef.current = false;
    }, []);

    useEffect(() => stopTimers, [stopTimers]);

    const start = useCallback(
        (title: string, subtitle = 'Mengunggah & memproses berkas impor...') => {
            stopTimers();
            hasServerPctRef.current = false;
            const key = `IMP-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;

            setState({
                open: true,
                title,
                subtitle,
                percent: 5,
                processed: undefined,
                total: undefined,
                currentItem: null,
            });

            // Gentle progression while server parses large workbooks before row updates arrive
            trickleRef.current = window.setInterval(() => {
                if (hasServerPctRef.current) return;
                setState((prev) => {
                    if (!prev.open || prev.percent >= 88) return prev;
                    const step = prev.percent < 40 ? 4 : prev.percent < 70 ? 2 : 1;
                    return { ...prev, percent: Math.min(88, prev.percent + step) };
                });
            }, 600);

            pollRef.current = window.setInterval(async () => {
                if (inFlightRef.current) return;
                inFlightRef.current = true;
                const ctrl = new AbortController();
                abortRef.current = ctrl;
                try {
                    const resp = await fetch(`/jobs/progress/${encodeURIComponent(key)}`, {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        signal: ctrl.signal,
                    });
                    if (!resp.ok) return;
                    const data = (await resp.json()) as JobProgressPayload | null;
                    if (!data) return;
                    hasServerPctRef.current = true;
                    setState((prev) => ({
                        ...prev,
                        percent: Math.max(prev.percent, data.percent),
                        subtitle: data.message || prev.subtitle,
                        processed: data.total > 0 ? data.processed : undefined,
                        total: data.total > 0 ? data.total : undefined,
                        currentItem: data.current_employee,
                    }));
                    if (data.status === 'done' || data.status === 'failed' || data.status === 'error') {
                        stopTimers();
                    }
                } catch {
                    // ignore transient or aborted polling errors while upload POST is in flight
                } finally {
                    inFlightRef.current = false;
                    if (abortRef.current === ctrl) {
                        abortRef.current = null;
                    }
                }
            }, 250);

            return key;
        },
        [stopTimers],
    );

    const onUploadProgress = useCallback(
        (progress?: { percentage?: number | null }) => {
            const pct = progress?.percentage;
            if (typeof pct !== 'number' || !Number.isFinite(pct) || hasServerPctRef.current) return;
            // Map upload 0-100% into 5-25% of overall ring so server parsing continues smoothly
            const mapped = Math.max(5, Math.min(25, Math.round(5 + pct * 0.2)));
            setState((prev) => ({
                ...prev,
                percent: Math.max(prev.percent, mapped),
                subtitle:
                    pct < 100
                        ? `Mengunggah berkas (${Math.round(pct)}%)...`
                        : 'Berkas diterima server, sedang memproses data...',
            }));
        },
        [],
    );

    const finish = useCallback(() => {
        stopTimers();
        setState((prev) => ({ ...prev, open: false, percent: 0, currentItem: null }));
    }, [stopTimers]);

    return { state, start, onUploadProgress, finish };
}
