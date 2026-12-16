import { Head, router, usePage } from '@inertiajs/react';
import { CalendarDays, ChevronLeft, ChevronRight, Pencil, Plus, Trash2 } from 'lucide-react';
import { FormEvent, useState } from 'react';
import AppHeader, { type SharedUser } from '../../components/AppHeader';
import ConfirmDeleteModal, { type DeleteTarget } from '../../components/ConfirmDeleteModal';
import InfoTooltip from '../../components/InfoTooltip';
import Modal from '../../components/Modal';
import { formatDateId } from '../../lib/dateFormat';

interface HolidayRow {
    id: number;
    holiday_date: string;
    name: string;
    notes: string | null;
}

interface PageProps {
    auth?: { user?: SharedUser };
    canManage: boolean;
    month: string;
    year: number;
    monthNumber: number;
    holidays: HolidayRow[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const WEEKDAY_LABELS = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];

function pad2(n: number): string {
    return String(n).padStart(2, '0');
}

function shiftMonth(year: number, month: number, delta: number): string {
    const d = new Date(year, month - 1 + delta, 1);
    return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}`;
}

export default function HrdHolidays({ canManage, year, monthNumber, holidays }: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState<HolidayRow | null>(null);
    const [form, setForm] = useState({ holiday_date: '', name: '', notes: '' });
    const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);
    const [saving, setSaving] = useState(false);

    const firstWeekday = (new Date(year, monthNumber - 1, 1).getDay() + 6) % 7;
    const daysInMonth = new Date(year, monthNumber, 0).getDate();
    const holidayByDate = new Map(holidays.map((h) => [h.holiday_date, h]));
    const cells: Array<{ day: number; iso: string; dow: number } | null> = [];
    for (let i = 0; i < firstWeekday; i += 1) cells.push(null);
    for (let day = 1; day <= daysInMonth; day += 1) {
        const iso = `${year}-${pad2(monthNumber)}-${pad2(day)}`;
        cells.push({ day, iso, dow: (firstWeekday + day - 1) % 7 });
    }

    function openCreate(date?: string) {
        setEditing(null);
        setForm({ holiday_date: date ?? `${year}-${pad2(monthNumber)}-01`, name: '', notes: '' });
        setModalOpen(true);
    }

    function openEdit(row: HolidayRow) {
        setEditing(row);
        setForm({ holiday_date: row.holiday_date, name: row.name, notes: row.notes ?? '' });
        setModalOpen(true);
    }

    function submit(e: FormEvent) {
        e.preventDefault();
        if (saving) return;
        setSaving(true);
        const url = editing ? `/hrd/holidays/${editing.id}/update` : '/hrd/holidays';
        router.post(
            url,
            { holiday_date: form.holiday_date, name: form.name, notes: form.notes || null },
            {
                preserveScroll: true,
                onSuccess: () => setModalOpen(false),
                onFinish: () => setSaving(false),
            },
        );
    }

    return (
        <>
            <Head title="Kalender Hari Libur" />
            <AppHeader active="holidays" />
            <main className="mx-auto w-full max-w-6xl px-4 py-6 sm:px-6">
                <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="flex items-center gap-2 text-lg font-bold text-slate-900">
                            <CalendarDays className="h-5 w-5 text-[#1E4D8C]" aria-hidden="true" />
                            Kalender Hari Libur
                            <InfoTooltip text="Sabtu dan Minggu default libur untuk semua departemen. Tanggal di kalender ini menjadi libur nasional/perusahaan tambahan. Security (kode departemen SEC) bekerja shift 24/7 sehingga tidak libur otomatis di akhir pekan atau hari libur." />
                        </h1>
                        <p className="mt-1 text-xs text-slate-600">
                            Atur hari libur nasional. Akhir pekan (Sabtu/Minggu) otomatis libur kecuali Security yang bekerja shift.
                        </p>
                    </div>
                    {canManage && (
                        <button
                            type="button"
                            onClick={() => openCreate()}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173d70] cursor-pointer"
                        >
                            <Plus className="h-3.5 w-3.5" aria-hidden="true" />
                            Tambah Hari Libur
                        </button>
                    )}
                </div>

                <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div className="mb-3 flex items-center justify-between">
                        <button
                            type="button"
                            onClick={() => router.get('/hrd/holidays', { month: shiftMonth(year, monthNumber, -1) }, { preserveState: true })}
                            className="inline-flex items-center gap-1 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            <ChevronLeft className="h-3.5 w-3.5" aria-hidden="true" />
                            Sebelumnya
                        </button>
                        <div className="text-sm font-bold text-slate-900">
                            {new Date(year, monthNumber - 1, 1).toLocaleDateString('id-ID', { month: 'long', year: 'numeric' })}
                        </div>
                        <button
                            type="button"
                            onClick={() => router.get('/hrd/holidays', { month: shiftMonth(year, monthNumber, 1) }, { preserveState: true })}
                            className="inline-flex items-center gap-1 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Berikutnya
                            <ChevronRight className="h-3.5 w-3.5" aria-hidden="true" />
                        </button>
                    </div>

                    <div className="grid grid-cols-7 gap-1 text-center text-[11px] font-semibold text-slate-500">
                        {WEEKDAY_LABELS.map((label) => (
                            <div key={label} className="py-1">{label}</div>
                        ))}
                    </div>
                    <div className="mt-1 grid grid-cols-7 gap-1">
                        {cells.map((cell, idx) => {
                            if (!cell) return <div key={`empty-${idx}`} className="min-h-20 rounded-lg bg-slate-50/60" />;
                            const holiday = holidayByDate.get(cell.iso);
                            const weekend = cell.dow === 5 || cell.dow === 6;
                            return (
                                <div
                                    key={cell.iso}
                                    className={`min-h-20 rounded-lg border p-1.5 text-left ${
                                        holiday
                                            ? 'border-red-200 bg-red-50'
                                            : weekend
                                              ? 'border-slate-200 bg-slate-100'
                                              : 'border-slate-200 bg-white'
                                    }`}
                                >
                                    <div className="flex items-center justify-between">
                                        <span className={`text-xs font-bold ${holiday ? 'text-red-700' : weekend ? 'text-slate-500' : 'text-slate-800'}`}>
                                            {cell.day}
                                        </span>
                                        {holiday && canManage && (
                                            <span className="flex items-center gap-0.5">
                                                <button
                                                    type="button"
                                                    onClick={() => openEdit(holiday)}
                                                    className="rounded p-0.5 text-slate-500 hover:bg-white hover:text-slate-800 cursor-pointer"
                                                    aria-label={`Edit ${holiday.name}`}
                                                >
                                                    <Pencil className="h-3 w-3" aria-hidden="true" />
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setDeleteTarget({
                                                            url: `/hrd/holidays/${holiday.id}/delete`,
                                                            title: 'Hapus Hari Libur',
                                                            description: `Hapus hari libur ${holiday.name} (${formatDateId(holiday.holiday_date)})?`,
                                                        })
                                                    }
                                                    className="rounded p-0.5 text-red-500 hover:bg-white hover:text-red-700 cursor-pointer"
                                                    aria-label={`Hapus ${holiday.name}`}
                                                >
                                                    <Trash2 className="h-3 w-3" aria-hidden="true" />
                                                </button>
                                            </span>
                                        )}
                                    </div>
                                    {holiday ? (
                                        <div className="mt-0.5 line-clamp-2 text-[10px] font-semibold text-red-700">{holiday.name}</div>
                                    ) : weekend ? (
                                        <div className="mt-0.5 text-[10px] text-slate-500">Libur</div>
                                    ) : canManage ? (
                                        <button
                                            type="button"
                                            onClick={() => openCreate(cell.iso)}
                                            className="mt-0.5 text-[10px] text-slate-400 hover:text-[#1E4D8C] cursor-pointer"
                                        >
                                            + libur
                                        </button>
                                    ) : null}
                                </div>
                            );
                        })}
                    </div>
                </div>

                <div className="mt-4 rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <h2 className="mb-2 text-xs font-bold text-slate-900">Daftar Hari Libur {year}</h2>
                    {holidays.length === 0 ? (
                        <p className="text-xs text-slate-500">Belum ada hari libur nasional terdaftar untuk tahun ini.</p>
                    ) : (
                        <ul className="divide-y divide-slate-100 text-xs">
                            {holidays.map((h) => (
                                <li key={h.id} className="flex items-start justify-between gap-3 py-2">
                                    <div>
                                        <span className="font-semibold text-slate-800">{formatDateId(h.holiday_date)}</span>
                                        <span className="mx-1.5 text-slate-400">·</span>
                                        <span className="text-slate-700">{h.name}</span>
                                        {h.notes && <div className="mt-0.5 text-[11px] text-slate-500">{h.notes}</div>}
                                    </div>
                                    {canManage && (
                                        <div className="flex items-center gap-1">
                                            <button
                                                type="button"
                                                onClick={() => openEdit(h)}
                                                className="rounded p-1 text-slate-500 hover:bg-slate-100 hover:text-slate-800 cursor-pointer"
                                                aria-label={`Edit ${h.name}`}
                                            >
                                                <Pencil className="h-3.5 w-3.5" aria-hidden="true" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setDeleteTarget({
                                                        url: `/hrd/holidays/${h.id}/delete`,
                                                        title: 'Hapus Hari Libur',
                                                        description: `Hapus hari libur ${h.name} (${formatDateId(h.holiday_date)})?`,
                                                    })
                                                }
                                                className="rounded p-1 text-red-500 hover:bg-red-50 hover:text-red-700 cursor-pointer"
                                                aria-label={`Hapus ${h.name}`}
                                            >
                                                <Trash2 className="h-3.5 w-3.5" aria-hidden="true" />
                                            </button>
                                        </div>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </main>

            <Modal
                open={modalOpen}
                onClose={() => {
                    if (!saving) setModalOpen(false);
                }}
                title={editing ? 'Edit Hari Libur' : 'Tambah Hari Libur'}
                subtitle="Tanggal libur nasional atau cuti bersama perusahaan."
                size="sm"
                preventClose={saving}
                footer={
                    <>
                        <button
                            type="button"
                            disabled={saving}
                            onClick={() => setModalOpen(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 cursor-pointer disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            form="holiday-form"
                            disabled={saving}
                            className="rounded-lg bg-[#1E4D8C] px-4 py-2 text-xs font-semibold text-white hover:bg-[#173d70] cursor-pointer disabled:opacity-60"
                        >
                            {saving ? 'Menyimpan...' : 'Simpan'}
                        </button>
                    </>
                }
            >
                <form id="holiday-form" onSubmit={submit} className="space-y-3">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-slate-700" htmlFor="holiday-date">
                            Tanggal
                        </label>
                        <input
                            id="holiday-date"
                            type="date"
                            required
                            value={form.holiday_date}
                            onChange={(e) => setForm({ ...form, holiday_date: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs text-slate-800 focus:border-[#1E4D8C] focus:outline-none"
                        />
                        {errors.holiday_date && <p className="mt-1 text-[11px] text-red-600">{errors.holiday_date}</p>}
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-slate-700" htmlFor="holiday-name">
                            Nama Hari Libur
                        </label>
                        <input
                            id="holiday-name"
                            type="text"
                            required
                            maxLength={160}
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            placeholder="Contoh: Hari Kemerdekaan RI"
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs text-slate-800 focus:border-[#1E4D8C] focus:outline-none"
                        />
                        {errors.name && <p className="mt-1 text-[11px] text-red-600">{errors.name}</p>}
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-slate-700" htmlFor="holiday-notes">
                            Catatan (opsional)
                        </label>
                        <textarea
                            id="holiday-notes"
                            rows={3}
                            maxLength={500}
                            value={form.notes}
                            onChange={(e) => setForm({ ...form, notes: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs text-slate-800 focus:border-[#1E4D8C] focus:outline-none"
                        />
                        {errors.notes && <p className="mt-1 text-[11px] text-red-600">{errors.notes}</p>}
                    </div>
                </form>
            </Modal>

            <ConfirmDeleteModal target={deleteTarget} onClose={() => setDeleteTarget(null)} />
        </>
    );
}
