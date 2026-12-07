import { Head, router } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import EmployeePicker from '../../components/EmployeePicker';

interface PageProps {
    canExport: boolean;
    periods: Array<{ id: number; code: string; name: string; start_date: string; end_date: string }>;
    selectedPeriodId: number | null;
    departments: Array<{ id: number; code: string; name: string }>;
    selectedDepartmentId: number | null;
    rankingBasis: string;
    employees: Array<{ id: number; employee_code: string; full_name: string; department_name: string }>;
    selectedEmployeeId: number | null;
    selectedEmployeeLabel?: string | null;
    stats: {
        complete_count: number;
        pending_count: number;
        eligible_count: number;
        snapshot_count: number;
    };
}

export default function Center(props: PageProps) {
    const [employeeId, setEmployeeId] = useState<number | null>(props.selectedEmployeeId);
    const [employeeLabel, setEmployeeLabel] = useState<string | null>(props.selectedEmployeeLabel ?? null);
    const [reportSearch, setReportSearch] = useState('');

    useEffect(() => {
        setEmployeeId(props.selectedEmployeeId);
        setEmployeeLabel(props.selectedEmployeeLabel ?? null);
    }, [props.selectedEmployeeId, props.selectedEmployeeLabel]);

    const applyFilter = (patch: Record<string, unknown>) => {
        router.get(
            '/reports',
            {
                period_id: props.selectedPeriodId ?? undefined,
                department_id: props.selectedDepartmentId ?? undefined,
                basis: props.rankingBasis,
                employee_id: employeeId ?? undefined,
                ...patch,
            },
            { preserveScroll: true, preserveState: true },
        );
    };

    const qs = (extra: Record<string, string | number | null | undefined> = {}) => {
        const params = new URLSearchParams();
        if (props.selectedPeriodId) params.set('period_id', String(props.selectedPeriodId));
        if (props.selectedDepartmentId) params.set('department_id', String(props.selectedDepartmentId));
        for (const [k, v] of Object.entries(extra)) {
            if (v !== undefined && v !== null && String(v) !== '') {
                params.set(k, String(v));
            }
        }
        const raw = params.toString();
        return raw ? `?${raw}` : '';
    };

    const reports = useMemo(
        () => [
            {
                code: 'RPT-02-SCORING',
                title: 'Ringkasan Skor Penilaian Periode',
                desc: 'Rekap lengkap skor 6 sumber, Final Score, kategori, status kelengkapan & hash SHA-256 snapshot.',
                pdf: `/reports/period-scoring/pdf${qs()}`,
                xlsx: `/reports/period-scoring/xlsx${qs()}`,
            },
            {
                code: 'RPT-03-PKWTT',
                title: 'Paket Rekomendasi Karyawan Tetap (PKWTT)',
                desc: 'Evaluasi 6 kriteria kelayakan PKWTT, skor kumulatif historis, keputusan manajemen & Nomor SK.',
                pdf: `/reports/permanent-recommendations/pdf${qs()}`,
                xlsx: `/reports/permanent-recommendations/xlsx${qs()}`,
            },
            {
                code: 'RPT-04-RANKING',
                title: 'Peringkat Karyawan per Kelompok Sejawat',
                desc: 'Ranking adil (tanpa PENDING sebagai 0), gap rata-rata sejawat, dan persentil kelompok.',
                pdf: `/reports/employee-ranking/pdf${qs({ basis: props.rankingBasis })}`,
                xlsx: `/reports/employee-ranking/xlsx${qs({ basis: props.rankingBasis })}`,
            },
            {
                code: 'RPT-05-HISTORICAL',
                title: 'Laporan Histori Kinerja Multi-Tahun',
                desc: 'Tren kinerja lintas tahun dengan skema pembobotan 50% / 30% / 20% dan normalisasi otomatis.',
                pdf: `/reports/historical-performance/pdf${qs()}`,
                xlsx: `/reports/historical-performance/xlsx${qs()}`,
            },
            {
                code: 'RPT-06-HRD',
                title: 'Rekap Absensi, Cuti & SP HRD',
                desc: 'Rekap kehadiran fingerprint, sakit/cuti dilindungi, keterlambatan, dan akumulasi SP terverifikasi.',
                xlsx: `/reports/hrd-summary/xlsx${qs()}`,
            },
            {
                code: 'RPT-07-PRODUCTION',
                title: 'Produktivitas Produksi & Log Downtime Operasional',
                desc: 'Capaian output aktual terhadap target terkalibrasi, earned SMV, rasio rework, dan log downtime.',
                xlsx: `/reports/production-smv/xlsx${qs()}`,
            },
            {
                code: 'RPT-08-QC',
                title: 'Atribusi Root-Cause Cacat QC',
                desc: 'Inspeksi QC aktual, FPY %, defect aktual (non-self-detected), serta analisis root cause.',
                xlsx: `/reports/qc-defect-attribution/xlsx${qs()}`,
            },
            {
                code: 'RPT-09-IE-HSE-5R',
                title: 'Matriks Kompetensi IE (Grade A–D) & Kepatuhan K3 / 5R',
                desc: 'Grade keahlian IE terverifikasi, kepatuhan APD/SOP individu, pelanggaran K3 & skor audit 5R.',
                xlsx: `/reports/ie-hse-fives/xlsx${qs()}`,
            },
        ],
        [props.selectedPeriodId, props.selectedDepartmentId, props.rankingBasis],
    );

    const filteredReports = useMemo(() => {
        const q = reportSearch.trim().toLowerCase();
        if (!q) return reports;
        return reports.filter(
            (r) =>
                r.code.toLowerCase().includes(q) ||
                r.title.toLowerCase().includes(q) ||
                r.desc.toLowerCase().includes(q),
        );
    }, [reports, reportSearch]);

    return (
        <>
            <Head title="Pusat Laporan Resmi (PDF & Excel) — EPMS" />
            <div className="min-h-screen bg-slate-50">
                <AppHeader active="reports" />
                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div className="bg-white rounded-xl border border-slate-200 p-5 flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h1 className="text-lg font-semibold text-slate-900">Pusat Laporan Resmi (PDF &amp; Excel)</h1>
                            <p className="text-xs text-slate-500 mt-0.5">
                                Setiap dokumen menyertakan metadata transparansi rumus, periode kalkulasi, sumber data &amp; referensi SHA-256 snapshot.
                            </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <select
                                value={props.selectedPeriodId ?? ''}
                                onChange={(e) => applyFilter({ period_id: e.target.value || undefined })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                            >
                                {props.periods.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.code} — {p.name}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={props.selectedDepartmentId ?? ''}
                                onChange={(e) =>
                                    applyFilter({ department_id: e.target.value || undefined, employee_id: undefined })
                                }
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                            >
                                <option value="">Semua Departemen</option>
                                {props.departments.map((d) => (
                                    <option key={d.id} value={d.id}>
                                        {d.name}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={props.rankingBasis}
                                onChange={(e) => applyFilter({ basis: e.target.value })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                            >
                                <option value="cumulative">Ranking: Kumulatif</option>
                                <option value="period">Ranking: Periode</option>
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Skor COMPLETE</p>
                            <p className="mt-1 text-2xl font-bold text-emerald-700 tabular-nums">
                                {props.stats.complete_count}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">PENDING ASSESSMENT</p>
                            <p className="mt-1 text-2xl font-bold text-amber-600 tabular-nums">
                                {props.stats.pending_count}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Layak PKWTT (6/6)</p>
                            <p className="mt-1 text-2xl font-bold text-indigo-700 tabular-nums">
                                {props.stats.eligible_count}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Snapshot SHA-256</p>
                            <p className="mt-1 text-2xl font-bold text-slate-900 tabular-nums">
                                {props.stats.snapshot_count}
                            </p>
                        </div>
                    </div>

                    <div className="bg-white rounded-xl border border-indigo-200 p-5 flex flex-wrap items-center justify-between gap-4">
                        <div className="space-y-1">
                            <span className="text-[10px] font-mono font-semibold text-indigo-700 bg-indigo-50 px-2 py-0.5 rounded">
                                RPT-01-DOSSIER
                            </span>
                            <h2 className="text-sm font-semibold text-slate-900">
                                Dossier Kinerja Karyawan Individu (PDF Resmi)
                            </h2>
                            <p className="text-xs text-slate-500">
                                Profil, rincian 6 modul, verifikasi integritas SHA-256, histori multi-tahun &amp; checklist kelayakan PKWTT.
                            </p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="w-72">
                                <EmployeePicker
                                    value={employeeId}
                                    selectedLabel={employeeLabel}
                                    onChange={(id, label) => {
                                        setEmployeeId(id);
                                        setEmployeeLabel(label);
                                    }}
                                    placeholder="Cari nama atau NIK karyawan..."
                                />
                            </div>
                            {employeeId && (
                                <a
                                    href={`/reports/employee-dossier/${employeeId}/pdf${props.selectedPeriodId ? `?period_id=${props.selectedPeriodId}` : ''}`}
                                    className="rounded-lg bg-slate-900 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-slate-800 whitespace-nowrap"
                                >
                                    Unduh Dossier PDF
                                </a>
                            )}
                        </div>
                    </div>

                    <div className="relative max-w-md">
                        <Search
                            className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 h-3.5 w-3.5 text-slate-400"
                            aria-hidden="true"
                        />
                        <input
                            value={reportSearch}
                            onChange={(e) => setReportSearch(e.target.value)}
                            placeholder="Cari jenis laporan (mis. HRD, PKWTT, QC, 5R)..."
                            className="w-full rounded-lg border border-slate-300 bg-white pl-9 pr-8 py-2 text-xs focus:border-[#1E4D8C] focus:outline-none"
                        />
                        {reportSearch && (
                            <button
                                type="button"
                                onClick={() => setReportSearch('')}
                                aria-label="Hapus filter laporan"
                                className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                            >
                                <X className="h-3.5 w-3.5" aria-hidden="true" />
                            </button>
                        )}
                    </div>

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        {filteredReports.map((rpt) => (
                            <div
                                key={rpt.code}
                                className="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4"
                            >
                                <div>
                                    <span className="text-[10px] font-mono font-semibold text-slate-600 bg-slate-100 px-2 py-0.5 rounded">
                                        {rpt.code}
                                    </span>
                                    <h3 className="mt-2 text-sm font-semibold text-slate-900">{rpt.title}</h3>
                                    <p className="mt-1 text-xs text-slate-500">{rpt.desc}</p>
                                </div>
                                {props.canExport ? (
                                    <div className="flex flex-wrap gap-2">
                                        {rpt.pdf && (
                                            <a
                                                href={rpt.pdf}
                                                className="rounded-lg bg-rose-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-800"
                                            >
                                                Ekspor PDF
                                            </a>
                                        )}
                                        <a
                                            href={rpt.xlsx}
                                            className="rounded-lg bg-emerald-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-800"
                                        >
                                            Ekspor Excel (.xlsx)
                                        </a>
                                    </div>
                                ) : (
                                    <p className="text-[11px] text-amber-700">
                                        Izin `reports.export` diperlukan untuk mengunduh berkas.
                                    </p>
                                )}
                            </div>
                        ))}
                        {filteredReports.length === 0 && (
                            <div className="md:col-span-2 rounded-xl border border-slate-200 bg-white p-8 text-center text-xs text-slate-500">
                                Tidak ada laporan yang cocok dengan pencarian &ldquo;{reportSearch}&rdquo;.
                            </div>
                        )}
                    </div>
                </main>
            </div>
        </>
    );
}
