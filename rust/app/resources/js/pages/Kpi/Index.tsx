import { Head, router, usePage } from '@inertiajs/react';
import { FormEvent, useMemo, useState } from 'react';
import AppHeader, { type SharedUser } from '../../components/AppHeader';

interface ProfileSummary {
    id: number;
    code: string;
    name: string;
    department_id: number | null;
    department_name: string | null;
    section_id: number | null;
    position_id: number | null;
    job_family: string;
    description: string | null;
    effective_date: string;
    version: number;
    is_active: boolean;
}

interface WeightRow {
    source_module: string;
    source_label: string;
    weight_pct: string;
    is_required: boolean;
    version: number;
    effective_date: string;
    change_notes: string | null;
}

interface IndicatorRow {
    id: number;
    source_module: string;
    source_label: string;
    code: string;
    name: string;
    description: string | null;
    data_source: string;
    weight_pct: string;
    min_score: string;
    max_score: string;
    applicable_position_id: number | null;
    applicable_position_name: string | null;
    effective_date: string;
    version: number;
    is_active: boolean;
    formula_type: string | null;
    formula_type_label: string | null;
    formula_expression: string | null;
    parameters_json: string | null;
    formula_effective_date: string | null;
}

interface FormulaVersionRow {
    id: number;
    version: number;
    formula_type: string;
    formula_type_label: string;
    formula_expression: string;
    parameters_json: string;
    effective_date: string;
    is_current: boolean;
    change_notes: string;
}

interface SimpleOrgOption {
    id: number;
    code: string;
    name: string;
    department_id: number | null;
}

interface ProfileSyncSummary {
    smv_enabled: boolean;
    profiles_scanned: number;
    profiles_updated: number;
    profiles_skipped: number;
    indicators_created: number;
    indicators_updated: number;
    indicators_deactivated: number;
    formulas_published: number;
}

interface PageProps {
    auth?: { user?: SharedUser };
    canManage: boolean;
    smvEnabled: boolean;
    filters: {
        profileId: number | null;
        search: string;
        source: string | null;
        showArchived: boolean;
        historyIndicatorId: number | null;
    };
    profiles: ProfileSummary[];
    activeWeights: WeightRow[];
    weightHistory: WeightRow[];
    indicators: IndicatorRow[];
    moduleWeightSums: Record<string, string>;
    formulaHistory: FormulaVersionRow[];
    departments: SimpleOrgOption[];
    positions: SimpleOrgOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const SOURCE_MODULES = [
    { key: 'hrd', label: 'HRD', full: 'HRD (Absensi, Disiplin, Pelatihan)' },
    { key: 'production', label: 'Kinerja / Produksi', full: 'Production / Operasional & SPV' },
    { key: 'qc', label: 'Kualitas / QC', full: 'Quality Control (QC)' },
    { key: 'ie', label: 'IE & Skill', full: 'Industrial Engineering & Skill Matrix' },
    { key: 'hse', label: 'K3 / HSE', full: 'Keselamatan & Kesehatan Kerja (HSE)' },
    { key: 'five_s', label: 'Audit 5R', full: 'Audit 5R (Ringkas–Rajin)' },
] as const;

const FORMULA_TYPES = [
    { key: 'percentage', label: 'Persentase Capaian' },
    { key: 'target_achievement', label: 'Pencapaian Target' },
    { key: 'defect_rate', label: 'Pengurangan Poin Cacat / Defect' },
    { key: 'productivity', label: 'Produktivitas Kerja (SMV)' },
    { key: 'skill_based', label: 'Penilaian Keahlian (Level L0–L4)' },
    { key: 'threshold', label: 'Batas Standar / Penalti Bertingkat' },
    { key: 'weighted_average', label: 'Rata-rata Berbobot' },
    { key: 'historical_weighted', label: 'Skor Historis Berbobot' },
] as const;

const TODAY = new Date().toISOString().slice(0, 10);

export default function KpiIndex({
    canManage,
    smvEnabled,
    filters,
    profiles,
    activeWeights,
    weightHistory,
    indicators,
    moduleWeightSums,
    formulaHistory,
    departments,
    positions,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;
    const syncSummary =
        flash.syncSummary && typeof flash.syncSummary === 'object'
            ? (flash.syncSummary as ProfileSyncSummary)
            : null;

    const selectedProfile = useMemo(
        () => profiles.find((p) => p.id === filters.profileId) ?? profiles[0] ?? null,
        [profiles, filters.profileId],
    );

    const [searchInput, setSearchInput] = useState(filters.search);
    const [showWeightHistory, setShowWeightHistory] = useState(false);

    // Weight Editor State initialized from activeWeights
    const initialWeightMap = useMemo(() => {
        const map: Record<string, { weight: string; required: boolean }> = {
            hrd: { weight: '20.00', required: true },
            production: { weight: '25.00', required: true },
            qc: { weight: '20.00', required: true },
            ie: { weight: '15.00', required: true },
            hse: { weight: '10.00', required: false },
            five_s: { weight: '10.00', required: false },
        };
        for (const w of activeWeights) {
            if (map[w.source_module]) {
                map[w.source_module] = {
                    weight: w.weight_pct,
                    required: w.is_required,
                };
            }
        }
        return map;
    }, [activeWeights]);

    const [weightEdits, setWeightEdits] = useState(initialWeightMap);
    const [weightEffDate, setWeightEffDate] = useState(TODAY);
    const [weightNotes, setWeightNotes] = useState('');
    const [savingWeights, setSavingWeights] = useState(false);

    // Sync state when profile switches
    const [lastWeightKey, setLastWeightKey] = useState(
        `${filters.profileId}:${activeWeights.map((w) => w.weight_pct).join(',')}`,
    );
    const currentWeightKey = `${filters.profileId}:${activeWeights.map((w) => w.weight_pct).join(',')}`;
    if (currentWeightKey !== lastWeightKey) {
        setLastWeightKey(currentWeightKey);
        setWeightEdits(initialWeightMap);
    }

    const totalWeightCents = SOURCE_MODULES.reduce((acc, m) => {
        const val = Number.parseFloat(weightEdits[m.key]?.weight || '0');
        return acc + (Number.isFinite(val) ? Math.round(val * 100) : 0);
    }, 0);

    // Modals
    const [profileModal, setProfileModal] = useState<ProfileSummary | 'new' | null>(null);
    const [profForm, setProfForm] = useState({
        code: '',
        name: '',
        department_id: '',
        position_id: '',
        job_family: 'sewing',
        description: '',
        effective_date: TODAY,
        is_active: true,
        reason: '',
    });

    const [createIndOpen, setCreateIndOpen] = useState(false);
    const [newInd, setNewInd] = useState({
        source_module: 'hrd',
        code: '',
        name: '',
        description: '',
        data_source: '',
        weight_pct: '10.00',
        min_score: '0.00',
        max_score: '100.00',
        applicable_position_id: '',
        effective_date: TODAY,
        is_active: true,
        formula_type: 'percentage',
        formula_expression: 'score',
        parameters_json: '{}',
        change_notes: '',
    });

    const [editInd, setEditInd] = useState<IndicatorRow | null>(null);
    const [editIndForm, setEditIndForm] = useState({
        name: '',
        description: '',
        data_source: '',
        weight_pct: '',
        min_score: '0.00',
        max_score: '100.00',
        applicable_position_id: '',
        is_active: true,
        reason: '',
    });

    const [formulaTarget, setFormulaTarget] = useState<IndicatorRow | null>(null);
    const [formulaForm, setFormulaForm] = useState({
        formula_type: 'percentage',
        formula_expression: '',
        parameters_json: '{}',
        effective_date: TODAY,
        change_notes: '',
    });

    const [syncing, setSyncing] = useState(false);

    function applyQuery(overrides: Record<string, string | number | boolean | null>) {
        const params: Record<string, string | number | boolean> = {};
        const pid = overrides.profile_id !== undefined ? overrides.profile_id : selectedProfile?.id ?? null;
        const search = overrides.search !== undefined ? overrides.search : searchInput;
        const source = overrides.source !== undefined ? overrides.source : filters.source;
        const arch = overrides.show_archived !== undefined ? overrides.show_archived : filters.showArchived;
        const hist =
            overrides.history_indicator_id !== undefined
                ? overrides.history_indicator_id
                : filters.historyIndicatorId;

        if (pid) params.profile_id = pid;
        if (search) params.search = String(search);
        if (source) params.source = String(source);
        if (arch) params.show_archived = 1;
        if (hist) params.history_indicator_id = Number(hist);

        router.get('/kpi', params, { preserveScroll: true });
    }

    function openProfileModal(target: ProfileSummary | 'new') {
        if (target === 'new') {
            setProfForm({
                code: '',
                name: '',
                department_id: '',
                position_id: '',
                job_family: 'sewing',
                description: '',
                effective_date: TODAY,
                is_active: true,
                reason: '',
            });
        } else {
            setProfForm({
                code: target.code,
                name: target.name,
                department_id: target.department_id ? String(target.department_id) : '',
                position_id: target.position_id ? String(target.position_id) : '',
                job_family: target.job_family,
                description: target.description ?? '',
                effective_date: target.effective_date,
                is_active: target.is_active,
                reason: '',
            });
        }
        setProfileModal(target);
    }

    function handleSaveProfile(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/kpi/profiles',
            {
                id: profileModal && profileModal !== 'new' ? profileModal.id : null,
                code: profForm.code,
                name: profForm.name,
                department_id: profForm.department_id ? Number(profForm.department_id) : null,
                position_id: profForm.position_id ? Number(profForm.position_id) : null,
                job_family: profForm.job_family,
                description: profForm.description || null,
                effective_date: profForm.effective_date || TODAY,
                is_active: profForm.is_active,
                reason: profForm.reason || null,
            },
            {
                onSuccess: () => setProfileModal(null),
            },
        );
    }

    function handleSaveWeights(e: FormEvent) {
        e.preventDefault();
        if (!selectedProfile) return;
        setSavingWeights(true);
        router.post(
            `/kpi/profiles/${selectedProfile.id}/weights`,
            {
                effective_date: weightEffDate,
                change_notes: weightNotes,
                hrd_weight: weightEdits.hrd.weight,
                hrd_required: weightEdits.hrd.required,
                production_weight: weightEdits.production.weight,
                production_required: weightEdits.production.required,
                qc_weight: weightEdits.qc.weight,
                qc_required: weightEdits.qc.required,
                ie_weight: weightEdits.ie.weight,
                ie_required: weightEdits.ie.required,
                hse_weight: weightEdits.hse.weight,
                hse_required: weightEdits.hse.required,
                five_s_weight: weightEdits.five_s.weight,
                five_s_required: weightEdits.five_s.required,
            },
            {
                preserveScroll: true,
                onFinish: () => setSavingWeights(false),
                onSuccess: () => setWeightNotes(''),
            },
        );
    }

    function handleCreateIndicator(e: FormEvent) {
        e.preventDefault();
        if (!selectedProfile) return;
        router.post(
            `/kpi/profiles/${selectedProfile.id}/indicators`,
            {
                ...newInd,
                applicable_position_id: newInd.applicable_position_id
                    ? Number(newInd.applicable_position_id)
                    : null,
            },
            {
                onSuccess: () => {
                    setCreateIndOpen(false);
                    setNewInd({ ...newInd, code: '', name: '', data_source: '', change_notes: '' });
                },
            },
        );
    }

    function handleUpdateIndicator(e: FormEvent) {
        e.preventDefault();
        if (!editInd) return;
        router.post(
            `/kpi/indicators/${editInd.id}`,
            {
                ...editIndForm,
                applicable_position_id: editIndForm.applicable_position_id
                    ? Number(editIndForm.applicable_position_id)
                    : null,
            },
            {
                preserveScroll: true,
                onSuccess: () => setEditInd(null),
            },
        );
    }

    function handlePublishFormula(e: FormEvent) {
        e.preventDefault();
        if (!formulaTarget) return;
        router.post(`/kpi/indicators/${formulaTarget.id}/formulas`, formulaForm, {
            preserveScroll: true,
            onSuccess: () => setFormulaTarget(null),
        });
    }

    function handleSyncSimplified() {
        setSyncing(true);
        router.post(
            '/kpi/sync-simplified',
            {},
            {
                preserveScroll: true,
                onFinish: () => setSyncing(false),
            },
        );
    }

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Konfigurasi KPI & Bobot — EPMS" />
            <AppHeader active="kpi" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                {/* Page Header */}
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">
                            Konfigurasi KPI, Bobot Modul & Versi Rumus
                        </h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Bobot sumber wajib tepat 100.00%. Setiap perubahan bobot dan rumus tersimpan
                            sebagai versi baru yang tidak menimpa histori penilaian lampau.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <span
                            className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium ring-1 ${
                                smvEnabled
                                    ? 'bg-indigo-50 text-indigo-700 ring-indigo-600/20'
                                    : 'bg-emerald-50 text-emerald-700 ring-emerald-600/20'
                            }`}
                        >
                            Mode Aktif: {smvEnabled ? 'SMV & IE Standard' : 'Line Produksi & SPV (Non-SMV)'}
                        </span>
                        {canManage && (
                            <button
                                type="button"
                                disabled={syncing}
                                onClick={handleSyncSimplified}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100 disabled:opacity-60 cursor-pointer"
                            >
                                {syncing ? 'Menyinkronkan...' : 'Sinkronkan Profil Standar'}
                            </button>
                        )}
                        {canManage && (
                            <button
                                type="button"
                                onClick={() => openProfileModal('new')}
                                className="rounded-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                            >
                                + Profil KPI
                            </button>
                        )}
                    </div>
                </div>

                {/* Toast & Validation Alerts */}
                {toast && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-800">
                        <p className="font-semibold">{toast}</p>
                        {syncSummary && (
                            <p className="mt-1 text-[11px] text-emerald-700">
                                Mode: {syncSummary.smv_enabled ? 'SMV' : 'Line Non-SMV'} · Profil dipindai:{' '}
                                {syncSummary.profiles_scanned} · Diperbarui: {syncSummary.profiles_updated} ·
                                Indikator baru: {syncSummary.indicators_created} · Diperbarui:{' '}
                                {syncSummary.indicators_updated} · Dinonaktifkan:{' '}
                                {syncSummary.indicators_deactivated}
                            </p>
                        )}
                    </div>
                )}
                {Object.keys(errors).length > 0 && (
                    <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700">
                        <p className="font-semibold">Validasi gagal:</p>
                        <ul className="mt-1 list-disc pl-5 space-y-0.5">
                            {Object.entries(errors).map(([field, msg]) => (
                                <li key={field}>
                                    <span className="font-mono text-[11px]">{field}</span>: {msg}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    {/* Left Column: Profile Directory */}
                    <aside className="lg:col-span-4 space-y-4">
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-3">
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    applyQuery({ search: searchInput });
                                }}
                                className="flex gap-2"
                            >
                                <input
                                    type="text"
                                    value={searchInput}
                                    onChange={(e) => setSearchInput(e.target.value)}
                                    placeholder="Cari kode / nama profil KPI..."
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs focus:border-indigo-500 focus:outline-none"
                                />
                                <button
                                    type="submit"
                                    className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer"
                                >
                                    Cari
                                </button>
                            </form>

                            <div className="space-y-1.5 max-h-[540px] overflow-y-auto pr-1">
                                {profiles.map((p) => {
                                    const active = selectedProfile?.id === p.id;
                                    return (
                                        <button
                                            key={p.id}
                                            type="button"
                                            onClick={() => applyQuery({ profile_id: p.id, history_indicator_id: null })}
                                            className={`w-full rounded-lg border p-3 text-left transition cursor-pointer ${
                                                active
                                                    ? 'border-indigo-600 bg-indigo-50/70'
                                                    : 'border-slate-200 bg-white hover:bg-slate-50'
                                            }`}
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-mono text-[11px] font-bold text-indigo-700">
                                                    {p.code}
                                                </span>
                                                <span
                                                    className={`rounded-full px-2 py-0.5 text-[10px] font-medium ${
                                                        p.is_active
                                                            ? 'bg-emerald-50 text-emerald-700'
                                                            : 'bg-slate-100 text-slate-600'
                                                    }`}
                                                >
                                                    {p.is_active ? `Aktif · v${p.version}` : 'Nonaktif'}
                                                </span>
                                            </div>
                                            <p className="mt-1 text-xs font-semibold text-slate-900">{p.name}</p>
                                            <p className="mt-0.5 text-[11px] text-slate-500">
                                                {p.department_name ?? 'Semua Departemen'} · Job family:{' '}
                                                <span className="font-mono">{p.job_family}</span>
                                            </p>
                                        </button>
                                    );
                                })}
                                {profiles.length === 0 && (
                                    <p className="py-6 text-center text-xs text-slate-500">
                                        Belum ada profil KPI sesuai pencarian.
                                    </p>
                                )}
                            </div>
                        </div>
                    </aside>

                    {/* Right Column: Selected Profile Detail */}
                    <section className="lg:col-span-8 space-y-6">
                        {selectedProfile ? (
                            <>
                                {/* Selected Profile Summary Card */}
                                <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div>
                                            <div className="flex items-center gap-2">
                                                <span className="rounded bg-indigo-50 px-2 py-0.5 font-mono text-xs font-bold text-indigo-700">
                                                    {selectedProfile.code}
                                                </span>
                                                <span className="text-xs text-slate-500">
                                                    Berlaku {selectedProfile.effective_date} · v{selectedProfile.version}
                                                </span>
                                            </div>
                                            <h2 className="mt-1 text-base font-bold text-slate-900">
                                                {selectedProfile.name}
                                            </h2>
                                            {selectedProfile.description && (
                                                <p className="mt-1 text-xs text-slate-600">
                                                    {selectedProfile.description}
                                                </p>
                                            )}
                                        </div>
                                        {canManage && (
                                            <button
                                                type="button"
                                                onClick={() => openProfileModal(selectedProfile)}
                                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                            >
                                                Ubah Profil
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {/* Module Weights Editor */}
                                <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs space-y-4">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <h3 className="text-sm font-bold text-slate-900">
                                                Bobot Sumber Penilaian (Harus Total 100.00%)
                                            </h3>
                                            <p className="text-[11px] text-slate-500">
                                                Perubahan bobot otomatis menerbitkan versi baru yang tidak mengubah histori lama.
                                            </p>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <span
                                                className={`rounded-full px-3 py-1 text-xs font-bold ring-1 ${
                                                    totalWeightCents === 10000
                                                        ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20'
                                                        : 'bg-red-50 text-red-700 ring-red-600/20'
                                                }`}
                                            >
                                                Total: {(totalWeightCents / 100).toFixed(2)}%
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => setShowWeightHistory((v) => !v)}
                                                className="rounded-lg border border-slate-300 px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                            >
                                                {showWeightHistory ? 'Tutup Histori' : `Histori Bobot (${weightHistory.length})`}
                                            </button>
                                        </div>
                                    </div>

                                    <form onSubmit={handleSaveWeights} className="space-y-4">
                                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                            {SOURCE_MODULES.map((m) => (
                                                <div
                                                    key={m.key}
                                                    className="rounded-lg border border-slate-200 bg-slate-50/60 p-3 space-y-2"
                                                >
                                                    <div className="flex items-center justify-between">
                                                        <span className="text-xs font-semibold text-slate-800">
                                                            {m.label}
                                                        </span>
                                                        <label className="flex items-center gap-1 text-[11px] text-slate-600">
                                                            <input
                                                                type="checkbox"
                                                                disabled={!canManage}
                                                                checked={weightEdits[m.key]?.required ?? false}
                                                                onChange={(e) =>
                                                                    setWeightEdits((prev) => ({
                                                                        ...prev,
                                                                        [m.key]: {
                                                                            ...prev[m.key],
                                                                            required: e.target.checked,
                                                                        },
                                                                    }))
                                                                }
                                                            />
                                                            Wajib
                                                        </label>
                                                    </div>
                                                    <div className="flex items-center gap-1.5">
                                                        <input
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                            max="100"
                                                            disabled={!canManage}
                                                            value={weightEdits[m.key]?.weight ?? '0.00'}
                                                            onChange={(e) =>
                                                                setWeightEdits((prev) => ({
                                                                    ...prev,
                                                                    [m.key]: {
                                                                        ...prev[m.key],
                                                                        weight: e.target.value,
                                                                    },
                                                                }))
                                                            }
                                                            className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-mono focus:border-indigo-500 focus:outline-none"
                                                        />
                                                        <span className="text-xs text-slate-500">%</span>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>

                                        {canManage && (
                                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-12 items-end">
                                                <div className="sm:col-span-3">
                                                    <label className="block text-[11px] font-medium text-slate-700 mb-1">
                                                        Tanggal Berlaku
                                                    </label>
                                                    <input
                                                        type="date"
                                                        required
                                                        value={weightEffDate}
                                                        onChange={(e) => setWeightEffDate(e.target.value)}
                                                        className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                                                    />
                                                </div>
                                                <div className="sm:col-span-6">
                                                    <label className="block text-[11px] font-medium text-slate-700 mb-1">
                                                        Catatan Perubahan Bobot (min 5 karakter)
                                                    </label>
                                                    <input
                                                        type="text"
                                                        required
                                                        minLength={5}
                                                        value={weightNotes}
                                                        onChange={(e) => setWeightNotes(e.target.value)}
                                                        placeholder="Alasan penyesuaian bobot modul KPI..."
                                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                                    />
                                                </div>
                                                <div className="sm:col-span-3 flex justify-end">
                                                    <button
                                                        type="submit"
                                                        disabled={savingWeights}
                                                        className="w-full rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-60 cursor-pointer"
                                                    >
                                                        {savingWeights ? 'Menyimpan...' : 'Simpan Bobot Baru'}
                                                    </button>
                                                </div>
                                            </div>
                                        )}
                                    </form>

                                    {showWeightHistory && weightHistory.length > 0 && (
                                        <div className="mt-3 border-t border-slate-200 pt-3 overflow-x-auto">
                                            <table className="w-full text-left text-xs">
                                                <thead className="text-[11px] text-slate-500 border-b border-slate-200">
                                                    <tr>
                                                        <th className="py-1.5 pr-3">Versi</th>
                                                        <th className="py-1.5 pr-3">Modul</th>
                                                        <th className="py-1.5 pr-3">Bobot</th>
                                                        <th className="py-1.5 pr-3">Berlaku</th>
                                                        <th className="py-1.5">Catatan</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-slate-100">
                                                    {weightHistory.slice(0, 18).map((w, idx) => (
                                                        <tr key={`${w.source_module}-${w.version}-${idx}`}>
                                                            <td className="py-1.5 pr-3 font-mono">v{w.version}</td>
                                                            <td className="py-1.5 pr-3">{w.source_label}</td>
                                                            <td className="py-1.5 pr-3 font-mono">{w.weight_pct}%</td>
                                                            <td className="py-1.5 pr-3">{w.effective_date}</td>
                                                            <td className="py-1.5 text-slate-600">
                                                                {w.change_notes ?? '-'}
                                                            </td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}
                                </div>

                                {/* Indicators & Formulas */}
                                <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs space-y-4">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <h3 className="text-sm font-bold text-slate-900">
                                                Indikator & Rumus Penilaian ({indicators.length})
                                            </h3>
                                            <div className="mt-1 flex flex-wrap gap-1.5">
                                                {Object.entries(moduleWeightSums).map(([modKey, sumStr]) => (
                                                    <span
                                                        key={modKey}
                                                        className={`rounded px-2 py-0.5 text-[10px] font-mono ${
                                                            sumStr === '100.00'
                                                                ? 'bg-emerald-50 text-emerald-700'
                                                                : 'bg-amber-50 text-amber-700'
                                                        }`}
                                                    >
                                                        {modKey}: {sumStr}%
                                                    </span>
                                                ))}
                                            </div>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <label className="flex items-center gap-1.5 text-xs text-slate-600">
                                                <input
                                                    type="checkbox"
                                                    checked={filters.showArchived}
                                                    onChange={(e) => applyQuery({ show_archived: e.target.checked })}
                                                />
                                                Tampilkan Arsip
                                            </label>
                                            {canManage && (
                                                <button
                                                    type="button"
                                                    onClick={() => setCreateIndOpen(true)}
                                                    className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800 cursor-pointer"
                                                >
                                                    + Indikator
                                                </button>
                                            )}
                                        </div>
                                    </div>

                                    {/* Source filter pills */}
                                    <div className="flex flex-wrap gap-1.5">
                                        <button
                                            type="button"
                                            onClick={() => applyQuery({ source: null })}
                                            className={`rounded-full px-3 py-1 text-xs font-medium cursor-pointer ${
                                                !filters.source
                                                    ? 'bg-indigo-600 text-white'
                                                    : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                                            }`}
                                        >
                                            Semua Modul
                                        </button>
                                        {SOURCE_MODULES.map((m) => (
                                            <button
                                                key={m.key}
                                                type="button"
                                                onClick={() => applyQuery({ source: m.key })}
                                                className={`rounded-full px-3 py-1 text-xs font-medium cursor-pointer ${
                                                    filters.source === m.key
                                                        ? 'bg-indigo-600 text-white'
                                                        : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                                                }`}
                                            >
                                                {m.label}
                                            </button>
                                        ))}
                                    </div>

                                    <div className="overflow-x-auto">
                                        <table className="w-full text-left text-xs">
                                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                                <tr>
                                                    <th className="px-3 py-2">Indikator</th>
                                                    <th className="px-3 py-2">Modul</th>
                                                    <th className="px-3 py-2">Bobot</th>
                                                    <th className="px-3 py-2">Rumus Aktif</th>
                                                    <th className="px-3 py-2 text-right">Aksi</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-100">
                                                {indicators.map((ind) => (
                                                    <tr key={ind.id} className={!ind.is_active ? 'opacity-60' : ''}>
                                                        <td className="px-3 py-2.5 align-top">
                                                            <p className="font-mono text-[11px] font-bold text-indigo-700">
                                                                {ind.code}
                                                            </p>
                                                            <p className="font-semibold text-slate-900">{ind.name}</p>
                                                            <p className="text-[11px] text-slate-500">
                                                                Sumber: {ind.data_source}
                                                                {ind.applicable_position_name
                                                                    ? ` · Jabatan: ${ind.applicable_position_name}`
                                                                    : ''}
                                                            </p>
                                                        </td>
                                                        <td className="px-3 py-2.5 align-top">
                                                            <span className="rounded bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700">
                                                                {ind.source_label}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2.5 align-top font-mono font-semibold">
                                                            {ind.weight_pct}%
                                                        </td>
                                                        <td className="px-3 py-2.5 align-top">
                                                            <p className="font-medium text-slate-800">
                                                                {ind.formula_type_label ?? '-'} (v{ind.version})
                                                            </p>
                                                            <p className="mt-0.5 font-mono text-[11px] text-slate-600 break-all max-w-xs">
                                                                {ind.formula_expression ?? '-'}
                                                            </p>
                                                        </td>
                                                        <td className="px-3 py-2.5 align-top text-right space-x-1 whitespace-nowrap">
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    applyQuery({ history_indicator_id: ind.id })
                                                                }
                                                                className="rounded border border-slate-300 px-2 py-1 text-[11px] hover:bg-slate-50 cursor-pointer"
                                                            >
                                                                Histori
                                                            </button>
                                                            {canManage && (
                                                                <>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => {
                                                                            setEditInd(ind);
                                                                            setEditIndForm({
                                                                                name: ind.name,
                                                                                description: ind.description ?? '',
                                                                                data_source: ind.data_source,
                                                                                weight_pct: ind.weight_pct,
                                                                                min_score: ind.min_score,
                                                                                max_score: ind.max_score,
                                                                                applicable_position_id:
                                                                                    ind.applicable_position_id
                                                                                        ? String(ind.applicable_position_id)
                                                                                        : '',
                                                                                is_active: ind.is_active,
                                                                                reason: '',
                                                                            });
                                                                        }}
                                                                        className="rounded border border-slate-300 px-2 py-1 text-[11px] hover:bg-slate-50 cursor-pointer"
                                                                    >
                                                                        Edit
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => {
                                                                            setFormulaTarget(ind);
                                                                            setFormulaForm({
                                                                                formula_type:
                                                                                    ind.formula_type ?? 'percentage',
                                                                                formula_expression:
                                                                                    ind.formula_expression ?? 'score',
                                                                                parameters_json:
                                                                                    ind.parameters_json ?? '{}',
                                                                                effective_date: TODAY,
                                                                                change_notes: '',
                                                                            });
                                                                        }}
                                                                        className="rounded bg-indigo-50 px-2 py-1 text-[11px] font-medium text-indigo-700 hover:bg-indigo-100 cursor-pointer"
                                                                    >
                                                                        Rumus Baru
                                                                    </button>
                                                                </>
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))}
                                                {indicators.length === 0 && (
                                                    <tr>
                                                        <td
                                                            colSpan={5}
                                                            className="px-3 py-8 text-center text-slate-500"
                                                        >
                                                            Belum ada indikator pada filter ini.
                                                        </td>
                                                    </tr>
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                {/* Formula Version History Panel */}
                                {filters.historyIndicatorId && (
                                    <div className="rounded-xl border border-indigo-200 bg-white p-5 shadow-xs space-y-3">
                                        <div className="flex items-center justify-between">
                                            <h3 className="text-sm font-bold text-slate-900">
                                                Riwayat Versi Rumus Indikator #{filters.historyIndicatorId}
                                            </h3>
                                            <button
                                                type="button"
                                                onClick={() => applyQuery({ history_indicator_id: null })}
                                                className="text-xs text-slate-500 hover:text-slate-800 cursor-pointer"
                                            >
                                                Tutup
                                            </button>
                                        </div>
                                        <div className="space-y-2">
                                            {formulaHistory.map((fv) => (
                                                <div
                                                    key={fv.id}
                                                    className={`rounded-lg border p-3 text-xs ${
                                                        fv.is_current
                                                            ? 'border-indigo-300 bg-indigo-50/50'
                                                            : 'border-slate-200 bg-slate-50'
                                                    }`}
                                                >
                                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                                        <span className="font-semibold">
                                                            v{fv.version} · {fv.formula_type_label}
                                                            {fv.is_current ? ' (Versi Aktif)' : ''}
                                                        </span>
                                                        <span className="text-[11px] text-slate-500">
                                                            Berlaku: {fv.effective_date}
                                                        </span>
                                                    </div>
                                                    <p className="mt-1 font-mono text-[11px] text-slate-700">
                                                        {fv.formula_expression}
                                                    </p>
                                                    <p className="mt-1 text-[11px] text-slate-500">
                                                        Param: <span className="font-mono">{fv.parameters_json}</span> ·{' '}
                                                        {fv.change_notes}
                                                    </p>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </>
                        ) : (
                            <div className="rounded-xl border border-slate-200 bg-white p-10 text-center text-xs text-slate-500">
                                Pilih profil KPI dari daftar sebelah kiri.
                            </div>
                        )}
                    </section>
                </div>
            </main>

            {/* Profile Modal */}
            {profileModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={handleSaveProfile}
                        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl space-y-3"
                    >
                        <h3 className="text-sm font-bold text-slate-900">
                            {profileModal === 'new' ? 'Buat Profil KPI Baru' : `Ubah Profil ${profileModal.code}`}
                        </h3>
                        <div className="grid grid-cols-2 gap-3 text-xs">
                            <div>
                                <label className="block font-medium mb-1">Kode Profil</label>
                                <input
                                    type="text"
                                    required
                                    value={profForm.code}
                                    onChange={(e) => setProfForm({ ...profForm, code: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Job Family</label>
                                <input
                                    type="text"
                                    required
                                    value={profForm.job_family}
                                    onChange={(e) => setProfForm({ ...profForm, job_family: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                        </div>
                        <div className="text-xs">
                            <label className="block font-medium mb-1">Nama Profil</label>
                            <input
                                type="text"
                                required
                                value={profForm.name}
                                onChange={(e) => setProfForm({ ...profForm, name: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-3 text-xs">
                            <div>
                                <label className="block font-medium mb-1">Departemen (Opsional)</label>
                                <select
                                    value={profForm.department_id}
                                    onChange={(e) => setProfForm({ ...profForm, department_id: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="">-- Semua --</option>
                                    {departments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Tanggal Berlaku</label>
                                <input
                                    type="date"
                                    value={profForm.effective_date}
                                    onChange={(e) => setProfForm({ ...profForm, effective_date: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                        </div>
                        <div className="text-xs">
                            <label className="block font-medium mb-1">Deskripsi</label>
                            <textarea
                                rows={2}
                                value={profForm.description}
                                onChange={(e) => setProfForm({ ...profForm, description: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <label className="flex items-center gap-2 text-xs">
                            <input
                                type="checkbox"
                                checked={profForm.is_active}
                                onChange={(e) => setProfForm({ ...profForm, is_active: e.target.checked })}
                            />
                            Profil Aktif
                        </label>
                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setProfileModal(null)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                            >
                                Simpan Profil
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Create Indicator Modal */}
            {createIndOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={handleCreateIndicator}
                        className="w-full max-w-xl rounded-2xl bg-white p-6 shadow-xl space-y-3 max-h-[90vh] overflow-y-auto text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Tambah Indikator KPI Baru</h3>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Modul Sumber</label>
                                <select
                                    value={newInd.source_module}
                                    onChange={(e) => setNewInd({ ...newInd, source_module: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    {SOURCE_MODULES.map((m) => (
                                        <option key={m.key} value={m.key}>
                                            {m.full}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Kode Indikator</label>
                                <input
                                    type="text"
                                    required
                                    value={newInd.code}
                                    onChange={(e) => setNewInd({ ...newInd, code: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Nama Indikator</label>
                                <input
                                    type="text"
                                    required
                                    value={newInd.name}
                                    onChange={(e) => setNewInd({ ...newInd, name: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Sumber Data</label>
                                <input
                                    type="text"
                                    required
                                    value={newInd.data_source}
                                    onChange={(e) => setNewInd({ ...newInd, data_source: e.target.value })}
                                    placeholder="misal: attendance_records"
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Bobot (%)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    required
                                    value={newInd.weight_pct}
                                    onChange={(e) => setNewInd({ ...newInd, weight_pct: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Jabatan Khusus</label>
                                <select
                                    value={newInd.applicable_position_id}
                                    onChange={(e) =>
                                        setNewInd({ ...newInd, applicable_position_id: e.target.value })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="">-- Semua --</option>
                                    {positions.map((pos) => (
                                        <option key={pos.id} value={pos.id}>
                                            {pos.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Tipe Rumus</label>
                                <select
                                    value={newInd.formula_type}
                                    onChange={(e) => setNewInd({ ...newInd, formula_type: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    {FORMULA_TYPES.map((ft) => (
                                        <option key={ft.key} value={ft.key}>
                                            {ft.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Ekspresi Rumus</label>
                            <input
                                type="text"
                                required
                                value={newInd.formula_expression}
                                onChange={(e) => setNewInd({ ...newInd, formula_expression: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Parameters JSON</label>
                            <input
                                type="text"
                                value={newInd.parameters_json}
                                onChange={(e) => setNewInd({ ...newInd, parameters_json: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setCreateIndOpen(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                            >
                                Tambah Indikator
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Edit Indicator Modal */}
            {editInd && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={handleUpdateIndicator}
                        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Edit Indikator {editInd.code}</h3>
                        <div>
                            <label className="block font-medium mb-1">Nama Indikator</label>
                            <input
                                type="text"
                                required
                                value={editIndForm.name}
                                onChange={(e) => setEditIndForm({ ...editIndForm, name: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Sumber Data</label>
                                <input
                                    type="text"
                                    required
                                    value={editIndForm.data_source}
                                    onChange={(e) => setEditIndForm({ ...editIndForm, data_source: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Bobot (%)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    required
                                    value={editIndForm.weight_pct}
                                    onChange={(e) => setEditIndForm({ ...editIndForm, weight_pct: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                        </div>
                        <label className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                checked={editIndForm.is_active}
                                onChange={(e) => setEditIndForm({ ...editIndForm, is_active: e.target.checked })}
                            />
                            Indikator Aktif
                        </label>
                        <div>
                            <label className="block font-medium mb-1">Alasan Perubahan (min 5 karakter)</label>
                            <input
                                type="text"
                                required
                                minLength={5}
                                value={editIndForm.reason}
                                onChange={(e) => setEditIndForm({ ...editIndForm, reason: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setEditInd(null)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                            >
                                Simpan Perubahan
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Publish Formula Version Modal */}
            {formulaTarget && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={handlePublishFormula}
                        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">
                            Terbitkan Versi Rumus Baru: {formulaTarget.code}
                        </h3>
                        <p className="text-[11px] text-slate-500">
                            Versi lama tetap tersimpan secara permanen (immutable). Tanggal berlaku wajib &ge;{' '}
                            {formulaTarget.formula_effective_date ?? formulaTarget.effective_date}.
                        </p>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Tipe Rumus</label>
                                <select
                                    value={formulaForm.formula_type}
                                    onChange={(e) => setFormulaForm({ ...formulaForm, formula_type: e.target.value })}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    {FORMULA_TYPES.map((ft) => (
                                        <option key={ft.key} value={ft.key}>
                                            {ft.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Tanggal Berlaku</label>
                                <input
                                    type="date"
                                    required
                                    value={formulaForm.effective_date}
                                    onChange={(e) =>
                                        setFormulaForm({ ...formulaForm, effective_date: e.target.value })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Ekspresi Rumus</label>
                            <textarea
                                rows={2}
                                required
                                value={formulaForm.formula_expression}
                                onChange={(e) =>
                                    setFormulaForm({ ...formulaForm, formula_expression: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Parameters JSON</label>
                            <textarea
                                rows={2}
                                value={formulaForm.parameters_json}
                                onChange={(e) =>
                                    setFormulaForm({ ...formulaForm, parameters_json: e.target.value })
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Catatan Versi (min 5 karakter)</label>
                            <input
                                type="text"
                                required
                                minLength={5}
                                value={formulaForm.change_notes}
                                onChange={(e) => setFormulaForm({ ...formulaForm, change_notes: e.target.value })}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setFormulaTarget(null)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                            >
                                Terbitkan Versi Rumus
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );
}
