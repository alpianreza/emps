import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import AppHeader from '../../components/AppHeader';

interface PageProps {
    canExport: boolean;
    periods: Array<{ id: number; code: string; name: string; start_date: string; end_date: string }>;
    selectedPeriodId: number | null;
    departments: Array<{ id: number; code: string; name: string }>;
    selectedDepartmentId: number | null;
    rankingBasis: string;
    employees: Array<{ id: number; employee_code: string; full_name: string; department_name: string }>;
    selectedEmployeeId: number | null;
    stats: {
        complete_count: number;
        pending_count: number;
        eligible_count: number;
        snapshot_count: number;
    };
}

export default function Center(props: PageProps) {
    const [employeeId, setEmployeeId] = useState<string>(
        props.selectedEmployeeId ? String(props.selectedEmployeeId) : '',
    );

    const applyFilter = (patch: Record<string, unknown>) => {
        router.get(
            '/reports',
            {
                period_id: props.selectedPeriodId ?? undefined,
                department_id: props.selectedDepartmentId ?? undefined,
                basis: props.rankingBasis,
                employee_id: employeeId || undefined,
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

    const reports = [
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
            desc: 'Rekap kehadiran fingerprint, sakit/cuti dilindungi, keterlambatan, dan status SP aktif.',
            xlsx: `/reports/hrd-summary/xlsx${qs()}`,
        },
        {
            code: 'RPT-07-PRODUCTION',
            title: 'Produktivitas SMV & Log Downtime Operasional',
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
            title: 'Matriks Kompetensi IE (L0–L4) & Kepatuhan K3 / 5R',
            desc: 'Level skill IE terverifikasi, kepatuhan APD/SOP individu, pelanggaran K3 & skor audit 5R.',
            xlsx: `/reports/ie-hse-fives/xlsx${qs()}`,
        },
    ];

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
                            <select value={props.selectedPeriodId ?? ''} onChange={(e) => applyFilter({ period_id: e.target.value || undefined })} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs">
                                {props.periods.map((p) => <option key={p.id} value={p.id}>{p.code} — {p.name}</option>)}
                            </select>
                            <select value={props.selectedDepartmentId ?? ''} onChange={(e) => applyFilter({ department_id: e.target.value || undefined })} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs">
                                <option value="">Semua Departemen</option>
                                {props.departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                            </select>
                            <select value={props.rankingBasis} onChange={(e) => applyFilter({ basis: e.target.value })} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs">
                                <option value="cumulative">Ranking: Kumulatif</option>
                                <option value="period">Ranking: Periode</option>
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Skor COMPLETE</p>
                            <p className="mt-1 text-2xl font-bold text-emerald-700 tabular-nums">{props.stats.complete_count}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">PENDING ASSESSMENT</p>
                            <p className="mt-1 text-2xl font-bold text-amber-600 tabular-nums">{props.stats.pending_count}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Layak PKWTT (6/6)</p>
                            <p className="mt-1 text-2xl font-bold text-indigo-700 tabular-nums">{props.stats.eligible_count}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Snapshot SHA-256</p>
                            <p className="mt-1 text-2xl font-bold text-slate-900 tabular-nums">{props.stats.snapshot_count}</p>
                        </div>
                    </div>

                    <div className="bg-white rounded-xl border border-indigo-200 p-5 flex flex-wrap items-center justify-between gap-4">
                        <div className="space-y-1">
                            <span className="text-[10px] font-mono font-semibold text-indigo-700 bg-indigo-50 px-2 py-0.5 rounded">RPT-01-DOSSIER</span>
                            <h2 className="text-sm font-semibold text-slate-900">Dossier Kinerja Karyawan Individu (PDF Resmi)</h2>
                            <p className="text-xs text-slate-500">Profil, rincian 6 modul, verifikasi integritas SHA-256, histori multi-tahun &amp; checklist kelayakan PKWTT.</p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <select value={employeeId} onChange={(e) => setEmployeeId(e.target.value)} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs min-w-[240px]">
                                {props.employees.map((emp) => (
                                    <option key={emp.id} value={emp.id}>
                                        {emp.employee_code} — {emp.full_name} ({emp.department_name})
                                    </option>
                                ))}
                            </select>
                            {employeeId && (
                                <a
                                    href={`/reports/employee-dossier/${employeeId}/pdf${props.selectedPeriodId ? `?period_id=${props.selectedPeriodId}` : ''}`}
                                    className="rounded-lg bg-slate-900 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-slate-800"
                                >
                                    Unduh Dossier PDF
                                </a>
                            )}
                        </div>
                    </div>

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        {reports.map((rpt) => (
                            <div key={rpt.code} className="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4">
                                <div>
                                    <span className="text-[10px] font-mono font-semibold text-slate-600 bg-slate-100 px-2 py-0.5 rounded">{rpt.code}</span>
                                    <h3 className="mt-2 text-sm font-semibold text-slate-900">{rpt.title}</h3>
                                    <p className="mt-1 text-xs text-slate-500">{rpt.desc}</p>
                                </div>
                                {props.canExport ? (
                                    <div className="flex flex-wrap gap-2">
                                        {rpt.pdf && (
                                            <a href={rpt.pdf} className="rounded-lg bg-rose-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-800">
                                                Ekspor PDF
                                            </a>
                                        )}
                                        <a href={rpt.xlsx} className="rounded-lg bg-emerald-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-800">
                                            Ekspor Excel (.xlsx)
                                        </a>
                                    </div>
                                ) : (
                                    <p className="text-[11px] text-amber-700">Izin `reports.export` diperlukan untuk mengunduh berkas.</p>
                                )}
                            </div>
                        ))}
                    </div>
                </main>
            </div>
        </>
    );
}
