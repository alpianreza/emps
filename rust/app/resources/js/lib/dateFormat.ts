export const MONTH_OPTIONS_ID = [
    { value: '01', label: 'Januari' },
    { value: '02', label: 'Februari' },
    { value: '03', label: 'Maret' },
    { value: '04', label: 'April' },
    { value: '05', label: 'Mei' },
    { value: '06', label: 'Juni' },
    { value: '07', label: 'Juli' },
    { value: '08', label: 'Agustus' },
    { value: '09', label: 'September' },
    { value: '10', label: 'Oktober' },
    { value: '11', label: 'November' },
    { value: '12', label: 'Desember' },
] as const;

/**
 * Return today's local calendar date as ISO `YYYY-MM-DD` (never UTC `toISOString().slice(0, 10)`,
 * which shifts backward by 1 day before 07:00 WIB).
 */
export function todayIsoLocal(): string {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

/**
 * Convert ISO `YYYY-MM-DD` string to `dd/mm/yyyy`.
 * Returns `—` for empty values, or the original string if not ISO.
 */
export function formatDateId(iso: string | null | undefined): string {
    if (!iso) return '—';
    const trimmed = iso.trim().slice(0, 10);
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(trimmed);
    if (!m) return iso;
    return `${m[3]}/${m[2]}/${m[1]}`;
}

export function isoToDdMmYyyy(iso: string): string {
    const trimmed = iso.trim().slice(0, 10);
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(trimmed);
    if (!m) return '';
    return `${m[3]}/${m[2]}/${m[1]}`;
}

/**
 * Parse `dd/mm/yyyy` (validating actual calendar date) into ISO `YYYY-MM-DD`.
 */
export function ddMmYyyyToIso(raw: string): string | null {
    const trimmed = raw.trim();
    const m = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(trimmed);
    if (!m) return null;
    const dd = Number(m[1]);
    const mm = Number(m[2]);
    const yyyy = Number(m[3]);
    if (yyyy < 1900 || yyyy > 2100 || mm < 1 || mm > 12 || dd < 1 || dd > 31) {
        return null;
    }
    const probe = new Date(Date.UTC(yyyy, mm - 1, dd));
    if (
        probe.getUTCFullYear() !== yyyy ||
        probe.getUTCMonth() + 1 !== mm ||
        probe.getUTCDate() !== dd
    ) {
        return null;
    }
    return `${String(yyyy).padStart(4, '0')}-${String(mm).padStart(2, '0')}-${String(dd).padStart(2, '0')}`;
}
