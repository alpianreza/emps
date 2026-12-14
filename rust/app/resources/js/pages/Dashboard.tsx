import { Head, Link, router, usePage } from '@inertiajs/react';
import AppHeader, { type SharedUser } from '../components/AppHeader';

interface PageProps {
    auth: { user: SharedUser | null };
    roles: string[];
    permissionsCount: number;
    laravelVersion: string;
    smvEnabled: boolean;
    periods: Array<{ id: number; code: string; name: string; status: string }>;
    selectedPeriodId: number | null;
    totalEmployees: number;
    contractEmployees: number;
    permanentEmployees: number;
    potentialPermanentCount: number;
    eligiblePermanentCount: number;
    expiringCount: number;
    warningDays: number;
    minTenureMonths: number;
    scoringCompleteCount: number;
    scoringPendingCount: number;
    companyAverageScore: string | null;
    companyScoreCategoryLabel: string;
    sourceProgress: Array<{ key: string; label: string; covered_count: number; denominator: number }>;
    scoreDistribution: Array<{ code: string; label: string; color: string; count: number }>;
    departmentScores: Array<{ department_name: string; average_score: string; complete_count: number }>;
    multiYearTrend: Array<{ year: string; average_score: string; employees_count: number }>;
    expiringContracts: Array<{ id: number; employee_code: string; full_name: string; department_name: string; contract_end: string }>;
    topPermanentCandidates: Array<{ id: number; employee_id: number; employee_code: string; full_name: string; department_name: string; position_name: string; tenure_months: number; cumulative_score: string | null }>;
    pendingSample: Array<{ id: number; employee_id: number; employee_code: string; full_name: string; department_name: string }>;
    recentMovements: Array<{ id: number; employee_code: string; full_name: string; movement_type: string; effective_date: string; to_department: string; to_position: string }>;
    [key: string]: unknown;
}

export default function Dashboard(props: PageProps) {
    const { auth } = usePage<PageProps>().props;
    const user = auth.user;
    const isSuperAdmin = props.roles.includes('Super Admin');
    const can = (perm: string) => isSuperAdmin || (user?.permissions.includes(perm) ?? false);

    const maxDistCount = Math.max(1, ...props.scoreDistribution.map((d) => d.count));

    const modules = [
        { href: '/scoring', title: 'Mesin Skor & Snapshot SHA-256', desc: 'Kalkulasi komposit 6 sumber eksak, inspeksi versi snapshot immutable & kunci periode.', badge: 'Wave 5', show: can('scoring.view') },
        { href: '/historical-performance', title: 'Histori Multi-Tahun (50/30/20)', desc: 'Akumulasi lintas tahun otomatis, normalisasi <3 tahun & riwayat jabatan.', badge: 'Wave 5', show: can('scoring.view') },
        { href: '/permanent-recommendations', title: 'Rekomendasi Karyawan Tetap (PKWTT)', desc: 'Gate 6 kriteria kelayakan objektif, keputusan manajemen & konversi kontrak PKWTT.', badge: 'Wave 5', show: can('kartap.view') },
        { href: '/ranking', title: 'Peringkat Kelompok Sejawat', desc: 'Kompetisi adil per departemen/bagian/jabatan; status PENDING dipisah tanpa 0.', badge: 'Wave 5', show: can('ranking.view') },
        { href: '/reports', title: 'Pusat Laporan Resmi (PDF & Excel)', desc: '9 paket ekspor resmi RPT-01..RPT-09 dengan metadata & hash SHA-256.', badge: 'Wave 5', show: can('reports.view') },
        { href: '/hrd', title: 'Penilaian HRD (Data-Driven)', desc: 'Skor 5 indikator (Kehadiran, Ketepatan Waktu, Disiplin, Jam Kerja, Pelatihan tambahan), impor fingerprint CSV & Dry-Run rekap absen Excel.', badge: 'Wave 1', show: can('hrd.view') },
        { href: '/production', title: 'Penilaian Produksi & Line', desc: 'Pencapaian target & produktivitas manpower Line (Non-SMV) maupun Earned SMV.', badge: 'Wave 4', show: can('production.view') },
        { href: '/qc', title: 'Quality Control (QC)', desc: 'Defect aktual, First Pass Yield (FPY), & rework oleh Inspektor QC.', badge: 'Wave 4', show: can('qc.view') },
        { href: '/ie', title: 'IE & Skill Matrix (A–D)', desc: 'Asesmen kompetensi terverifikasi berkala & standar SMV.', badge: 'Wave 4', show: can('ie.view') },
        { href: '/hse', title: 'K3 / Safety Inspection (HSE)', desc: 'Checklist 6-item, APD, SOP keselamatan, & verifikasi pelanggaran K3.', badge: 'Wave 4', show: can('hse.view') },
        { href: '/five-s', title: 'Audit 5R (Ringkas–Rajin)', desc: 'Checklist 5 pilar × 4 item objektif serta tindak lanjut temuan.', badge: 'Wave 4', show: can('five-s.view') },
        { href: '/organization', title: 'Struktur Organisasi', desc: 'Master Departemen, Bagian, Jabatan KPI & Lokasi Kerja.', badge: 'Wave 2', show: can('organization.view') },
        { href: '/employees', title: 'Master Karyawan & Masterlist', desc: 'Direktori karyawan, pencatatan mutasi & impor Masterlist Excel HRD.', badge: 'Wave 2', show: can('employees.view-any') },
        { href: '/kpi', title: 'Konfigurasi KPI & Bobot', desc: 'Profil jabatan, bobot modul 100.00%, versi rumus & sakelar SMV.', badge: 'Wave 3', show: can('kpi.view') },
        { href: '/corrections', title: 'Pengajuan Koreksi Data', desc: 'Koreksi bukti SHA-256 & approval 2-tahap HRD Manager → Manajemen.', badge: 'Wave 3', show: can('corrections.submit') || can('corrections.view-any') || can('corrections.approve') },
        { href: '/audit-logs', title: 'Audit Log & Pengaturan', desc: 'Jejak audit immutable, manajemen RBAC & periode penilaian.', badge: 'Wave 3', show: can('audit-logs.view') || can('settings.manage') },
    ].filter((m) => m.show);

    return (
        <>
            <Head title="Dashboard Eksekutif — EPMS | PT YoungHyun Star" />
            <div className="min-h-screen bg-slate-50">
                <AppHeader active="dashboard" />
                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
                    <div className="bg-white rounded-xl border border-[#E4E7EC] p-5 flex flex-wrap items-center justify-between gap-4">
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <h1 className="text-lg sm:text-xl font-semibold tracking-[-0.015em] text-slate-900">
                                    Dashboard Eksekutif — {user?.name ?? 'Pengguna'}
                                </h1>
                                <span className="inline-flex items-center rounded-md border border-[#D8E5F8] bg-[#EEF4FC] px-2 py-0.5 text-[11px] font-semibold text-[#1E4D8C] whitespace-nowrap">
                                    {props.smvEnabled ? 'Individual SMV' : 'Line Non-SMV'}
                                </span>
                            </div>
                            <p className="mt-1 text-xs text-slate-500">
                                Peran: {props.roles.join(', ') || 'Pengguna'} ({props.permissionsCount} izin aktif)
                            </p>
                        </div>

                        {props.periods.length > 0 && (
                            <select
                                value={props.selectedPeriodId ?? ''}
                                onChange={(e) =>
                                    router.get(
                                        '/dashboard',
                                        { period_id: e.target.value },
                                        { preserveState: true, preserveScroll: true },
                                    )
                                }
                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800"
                            >
                                {props.periods.map((p) => (
                                    <option key={p.id} value={p.id}>{p.code} — {p.name} ({p.status.toUpperCase()})</option>
                                ))}
                            </select>
                        )}
                    </div>

                    {/* Executive KPI Cards */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Karyawan Aktif</p>
                            <p className="mt-1 text-2xl font-bold text-slate-900 tabular-nums">{props.totalEmployees}</p>
                            <p className="mt-1 text-[11px] text-slate-500">PKWT: {props.contractEmployees} · Tetap (PKWTT): {props.permanentEmployees}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Rata-Rata Perusahaan</p>
                            <p className="mt-1 text-2xl font-bold text-indigo-700 font-mono tabular-nums">{props.companyAverageScore ?? '—'}</p>
                            <p className="mt-1 text-[11px] text-slate-500">{props.companyScoreCategoryLabel}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Kelengkapan Penilaian</p>
                            <p className="mt-1 text-2xl font-bold text-emerald-700 tabular-nums">{props.scoringCompleteCount} <span className="text-sm font-normal text-slate-500">/ {props.scoringCompleteCount + props.scoringPendingCount}</span></p>
                            <p className="mt-1 text-[11px] text-amber-700">{props.scoringPendingCount} berstatus Pending Assessment</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Layak Tetap (PKWTT)</p>
                            <p className="mt-1 text-2xl font-bold text-emerald-700 tabular-nums">{props.eligiblePermanentCount}</p>
                            <p className="mt-1 text-[11px] text-slate-500">{props.potentialPermanentCount} PKWT masa kerja &ge; {props.minTenureMonths} bln</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Kontrak Segera Berakhir</p>
                            <p className="mt-1 text-2xl font-bold text-amber-600 tabular-nums">{props.expiringCount}</p>
                            <p className="mt-1 text-[11px] text-slate-500">Dalam {props.warningDays} hari ke depan</p>
                        </div>
                    </div>

                    {/* 6 Source Completeness */}
                    <div className="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                        <h2 className="text-sm font-semibold text-slate-900">Kesiapan Data 6 Sumber Penilaian</h2>
                        <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3">
                            {props.sourceProgress.map((sp) => {
                                const pct = sp.denominator > 0 ? Math.min(100, Math.round((sp.covered_count / sp.denominator) * 100)) : 0;
                                return (
                                    <div key={sp.key} className="rounded-lg border border-slate-200 p-3 space-y-1.5">
                                        <p className="text-[11px] font-semibold text-slate-800">{sp.label}</p>
                                        <p className="text-sm font-mono font-bold text-slate-900">{sp.covered_count} / {sp.denominator}</p>
                                        <div className="h-1.5 rounded-full bg-slate-100 overflow-hidden">
                                            <div className="h-full bg-indigo-600 rounded-full" style={{ width: `${pct}%` }} />
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>

                    {/* Score Distribution + Department Comparison */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                            <h2 className="text-sm font-semibold text-slate-900">Distribusi Kategori Skor Periode</h2>
                            <div className="space-y-2">
                                {props.scoreDistribution.map((band) => (
                                    <div key={band.code} className="space-y-1">
                                        <div className="flex justify-between text-xs">
                                            <span className="text-slate-700">{band.label}</span>
                                            <span className="font-mono font-semibold text-slate-900">{band.count}</span>
                                        </div>
                                        <div className="h-2 rounded-full bg-slate-100 overflow-hidden">
                                            <div className="h-full rounded-full" style={{ width: `${(band.count / maxDistCount) * 100}%`, backgroundColor: band.color }} />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                            <h2 className="text-sm font-semibold text-slate-900">Rata-Rata Skor per Departemen &amp; Tren Multi-Tahun</h2>
                            {props.departmentScores.length === 0 ? (
                                <p className="text-xs text-slate-500">Belum ada skor COMPLETE departemen pada periode aktif.</p>
                            ) : (
                                <div className="space-y-2">
                                    {props.departmentScores.slice(0, 6).map((d) => (
                                        <div key={d.department_name} className="flex items-center justify-between text-xs border-b border-slate-100 pb-1.5">
                                            <span className="text-slate-700">{d.department_name} ({d.complete_count} COMPLETE)</span>
                                            <span className="font-mono font-semibold text-slate-900">{d.average_score}</span>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {props.multiYearTrend.length > 0 && (
                                <div className="pt-3 border-t border-slate-200">
                                    <p className="text-[11px] font-semibold uppercase text-slate-500 mb-2">Tren Kinerja Tahunan</p>
                                    <div className="flex flex-wrap gap-3">
                                        {props.multiYearTrend.map((t) => (
                                            <div key={t.year} className="rounded-lg bg-slate-50 border border-slate-200 px-3 py-1.5 text-xs">
                                                <span className="font-semibold text-slate-700">{t.year}:</span>{' '}
                                                <span className="font-mono font-bold text-indigo-700">{t.average_score}</span>{' '}
                                                <span className="text-[10px] text-slate-500">({t.employees_count})</span>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Candidates & Contract Watchlist */}
                    {(props.topPermanentCandidates.length > 0 || props.expiringContracts.length > 0) && (
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                            <div className="bg-white rounded-xl border border-slate-200 p-5 space-y-2">
                                <h2 className="text-sm font-semibold text-slate-900">Kandidat Utama Pengangkatan Karyawan Tetap (PKWTT)</h2>
                                {props.topPermanentCandidates.length === 0 ? (
                                    <p className="text-xs text-slate-500">Belum ada kandidat lolos 6 kriteria pada periode ini.</p>
                                ) : (
                                    <div className="divide-y divide-slate-100 text-xs">
                                        {props.topPermanentCandidates.map((c) => (
                                            <div key={c.id} className="py-2 flex justify-between items-center">
                                                <div>
                                                    <p className="font-semibold text-slate-900">{c.full_name} ({c.employee_code})</p>
                                                    <p className="text-[11px] text-slate-500">{c.department_name} · {c.tenure_months} bln</p>
                                                </div>
                                                <span className="font-mono font-bold text-emerald-700">{c.cumulative_score ?? '—'}</span>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                            <div className="bg-white rounded-xl border border-slate-200 p-5 space-y-2">
                                <h2 className="text-sm font-semibold text-slate-900">Peringatan Kontrak PKWT Segera Berakhir</h2>
                                {props.expiringContracts.length === 0 ? (
                                    <p className="text-xs text-slate-500">Tidak ada kontrak PKWT berakhir dalam {props.warningDays} hari.</p>
                                ) : (
                                    <div className="divide-y divide-slate-100 text-xs">
                                        {props.expiringContracts.map((e) => (
                                            <div key={e.id} className="py-2 flex justify-between items-center">
                                                <div>
                                                    <p className="font-semibold text-slate-900">{e.full_name} ({e.employee_code})</p>
                                                    <p className="text-[11px] text-slate-500">{e.department_name}</p>
                                                </div>
                                                <span className="font-mono font-semibold text-amber-700">{e.contract_end}</span>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                    )}

                    {/* Full Module Navigation Grid */}
                    {modules.length > 0 && (
                        <div className="bg-white rounded-xl border border-slate-200 p-5">
                            <h2 className="text-sm font-semibold text-slate-900 mb-4">Direktori Modul EPMS (Wave 1–5)</h2>
                            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                                {modules.map((m) => (
                                    <Link key={m.href} href={m.href} className="rounded-xl border border-slate-200 p-4 hover:border-indigo-400 hover:bg-indigo-50/30 transition-colors flex flex-col justify-between gap-2">
                                        <div>
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="text-xs font-semibold text-slate-900">{m.title}</p>
                                                <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600 shrink-0">{m.badge}</span>
                                            </div>
                                            <p className="mt-1 text-[11px] text-slate-500">{m.desc}</p>
                                        </div>
                                        <span className="text-[11px] font-semibold text-indigo-600">Buka Modul →</span>
                                    </Link>
                                ))}
                            </div>
                        </div>
                    )}
                </main>
            </div>
        </>
    );
}
