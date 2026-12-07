import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    Archive,
    Calculator,
    CheckCircle2,
    Code2,
    Database,
    HelpCircle,
    History,
    Lock,
    Pencil,
    Plus,
    RefreshCw,
    Search,
    ShieldAlert,
    SlidersHorizontal,
    Sparkles,
    Users,
    X,
} from 'lucide-react';
import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import AppHeader, { type SharedUser } from '../../components/AppHeader';
import CircularProgressOverlay from '../../components/CircularProgressOverlay';
import Modal from '../../components/Modal';
import {
    buildFormulaPreviewLines,
    defaultFormulaTemplateForType,
    FORMULA_TYPES,
    formatIdDate,
    formatPct,
    humanizeDataSource,
    hydrateVisualRuleFields,
    prettyJson,
    SOURCE_META_MAP,
    SOURCE_MODULES,
    type SourceKey,
    syncVisualRuleToFormula,
    type VisualRuleFields,
    WEIGHT_PRESETS,
} from '../../lib/kpiHelpers';

interface ProfileSummary {
    id: number;
    code: string;
    name: string;
    display_name: string;
    department_id: number | null;
    department_name: string | null;
    section_id: number | null;
    position_id: number | null;
    job_family: string;
    description: string | null;
    effective_date: string;
    version: number;
    is_active: boolean;
    covered_employees_count: number;
    indicators_count: number;
}

interface WeightRow {
    source_module: string;
    source_label: string;
    weight_pct: string;
    is_required: boolean;
    is_active: boolean;
    version: number;
    effective_date: string;
    change_notes: string | null;
    created_by_name: string | null;
    created_at: string | null;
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
    formulas_count: number;
    formula_version: number | null;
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
    created_by_name: string | null;
    created_at: string | null;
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

interface WeightSnapshotItem {
    source_module: string;
    source_label: string;
    weight_pct: string;
    is_required: boolean;
}

interface AffectedPeriodPreview {
    period_id: number;
    code: string;
    name: string;
    start_date: string;
    end_date: string;
    status: string;
    affected_employees_count: number;
    eligible_profile_employees_count: number;
    has_existing_results: boolean;
    can_recalculate: boolean;
    requires_reopen: boolean;
    reason: string;
}

interface WeightRecalcPreview {
    profile_id: number;
    profile_code: string;
    profile_name: string;
    weight_version: number;
    latest_version: number;
    is_stale: boolean;
    effective_date: string;
    change_notes: string;
    weights: WeightSnapshotItem[];
    confirmation_token: string;
    total_affected_employees: number;
    recalculable_periods_count: number;
    locked_periods_count: number;
    unaffected_before_effective_count: number;
    periods: AffectedPeriodPreview[];
}

interface PeriodRecalcOutcome {
    period_id: number;
    period_code: string;
    period_name: string;
    period_status: string;
    run_id: string;
    status: 'success' | 'failed';
    total_processed: number;
    complete_count: number;
    pending_count: number;
    error: string | null;
}

interface ProfileWeightRecalcReport {
    profile_id: number;
    profile_code: string;
    profile_name: string;
    weight_version: number;
    effective_date: string;
    confirmation_token: string;
    succeeded_periods: number;
    failed_periods: number;
    total_employees_recalculated: number;
    outcomes: PeriodRecalcOutcome[];
}

interface OpenPeriodOption {
    id: number;
    code: string;
    name: string;
    start_date: string;
    end_date: string;
    status: string;
}

interface PageProps {
    auth?: { user?: SharedUser };
    canManage: boolean;
    canRunScoring?: boolean;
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
    allWeights: WeightRow[];
    indicators: IndicatorRow[];
    moduleWeightSums: Record<string, string>;
    formulaHistory: FormulaVersionRow[];
    departments: SimpleOrgOption[];
    positions: SimpleOrgOption[];
    openPeriods?: OpenPeriodOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = new Date().toISOString().slice(0, 10);

function SlideOverDrawer({
    open,
    onClose,
    title,
    subtitle,
    children,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    subtitle?: string;
    children: React.ReactNode;
}) {
    useEffect(() => {
        if (!open) return;
        const prev = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') onClose();
        };
        document.addEventListener('keydown', onKey);
        return () => {
            document.body.style.overflow = prev;
            document.removeEventListener('keydown', onKey);
        };
    }, [open, onClose]);

    if (!open || typeof document === 'undefined') return null;

    return createPortal(
        <div
            className="epms-backdrop fixed inset-0 z-50 flex justify-end bg-slate-950/45 backdrop-blur-[2px]"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-label={title}
                className="flex h-full w-full max-w-xl flex-col overflow-hidden border-l border-[#E4E7EC] bg-white shadow-2xl"
            >
                <div className="h-[3px] w-full shrink-0 bg-[#1E4D8C]" aria-hidden="true" />
                <div className="flex items-start justify-between gap-3 border-b border-[#E4E7EC] px-6 py-4 shrink-0">
                    <div className="min-w-0">
                        <h3 className="text-base font-semibold tracking-[-0.01em] text-slate-900">
                            {title}
                        </h3>
                        {subtitle && (
                            <p className="mt-0.5 text-xs text-slate-500 truncate">{subtitle}</p>
                        )}
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup panel riwayat"
                        className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 cursor-pointer"
                    >
                        <X className="h-4 w-4" aria-hidden="true" />
                    </button>
                </div>
                <div className="epms-scroll-thin flex-1 overflow-y-auto p-6 space-y-4">
                    {children}
                </div>
            </div>
        </div>,
        document.body,
    );
}

export default function KpiIndex({
    canManage,
    canRunScoring = false,
    smvEnabled,
    filters,
    profiles,
    activeWeights,
    allWeights,
    indicators,
    formulaHistory,
    departments,
    positions,
    openPeriods = [],
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;
    const flashError = typeof flash.error === 'string' ? flash.error : null;
    const syncSummary =
        flash.syncSummary && typeof flash.syncSummary === 'object'
            ? (flash.syncSummary as ProfileSyncSummary)
            : null;
    const flashRecalcConfirm =
        flash.weightRecalcConfirm && typeof flash.weightRecalcConfirm === 'object'
            ? (flash.weightRecalcConfirm as WeightRecalcPreview)
            : null;
    const flashRecalcResult =
        flash.weightRecalcResult && typeof flash.weightRecalcResult === 'object'
            ? (flash.weightRecalcResult as ProfileWeightRecalcReport)
            : null;

    const selectedProfile = useMemo(
        () => profiles.find((p) => p.id === filters.profileId) ?? profiles[0] ?? null,
        [profiles, filters.profileId],
    );

    // Default effective date to the earliest open period's start_date so KPI edits
    // dynamically update all currently open periods (never silently skipped!).
    const earliestOpenPeriodStart = useMemo(() => {
        if (openPeriods.length === 0) return TODAY;
        return openPeriods.reduce(
            (min, p) => (p.start_date < min ? p.start_date : min),
            openPeriods[0].start_date,
        );
    }, [openPeriods]);

    // Dynamic Auto-Recalculation live circular progress controller
    const [weightAutoRecalc, setWeightAutoRecalc] = useState(true);
    const [dynSync, setDynSync] = useState<{
        open: boolean;
        title: string;
        subtitle: string;
        percent: number;
        processed?: number;
        total?: number;
        complete?: number;
        pending?: number;
        currentItem: string | null;
    }>({
        open: false,
        title: '',
        subtitle: '',
        percent: 0,
        currentItem: null,
    });
    const [dynSyncBanner, setDynSyncBanner] = useState<{
        tone: 'success' | 'error';
        text: string;
    } | null>(null);
    const dynPollRef = useRef<number | null>(null);

    function stopDynPolling() {
        if (dynPollRef.current !== null) {
            window.clearInterval(dynPollRef.current);
            dynPollRef.current = null;
        }
    }

    useEffect(() => () => stopDynPolling(), []);

    function startDynPolling(key: string, title: string) {
        stopDynPolling();
        setDynSyncBanner(null);
        setDynSync({
            open: true,
            title,
            subtitle: 'Menyelaraskan seluruh skor karyawan pada periode terbuka...',
            percent: 4,
            currentItem: null,
        });

        const tick = async () => {
            try {
                const resp = await fetch(`/jobs/progress/${encodeURIComponent(key)}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!resp.ok) return;
                const data = (await resp.json()) as {
                    total: number;
                    processed: number;
                    complete: number;
                    pending: number;
                    percent: number;
                    current_employee: string | null;
                    status: string;
                    message: string;
                } | null;
                if (!data) return;
                setDynSync((prev) => ({
                    ...prev,
                    percent: data.percent,
                    subtitle: data.message || prev.subtitle,
                    processed: data.total > 0 ? data.processed : undefined,
                    total: data.total > 0 ? data.total : undefined,
                    complete: data.total > 0 ? data.complete : undefined,
                    pending: data.total > 0 ? data.pending : undefined,
                    currentItem: data.current_employee,
                }));
                if (data.status === 'done' || data.status === 'error') {
                    stopDynPolling();
                    setDynSync((prev) => ({ ...prev, open: false }));
                    setDynSyncBanner({
                        tone: data.status === 'done' ? 'success' : 'error',
                        text: data.message,
                    });
                    router.reload();
                }
            } catch {
                // ignore transient network errors
            }
        };

        void tick();
        dynPollRef.current = window.setInterval(() => {
            void tick();
        }, 300);
    }

    // CONFIRM Weight Recalculation Dialog & Result State
    const [recalcConfirm, setRecalcConfirm] = useState<WeightRecalcPreview | null>(null);
    const [lastConfirmToken, setLastConfirmToken] = useState<string | null>(null);
    const [selectedRecalcPeriodIds, setSelectedRecalcPeriodIds] = useState<number[]>([]);
    const [recalcReason, setRecalcReason] = useState('');
    const [recalcBusy, setRecalcBusy] = useState(false);
    const [recalcPreviewLoading, setRecalcPreviewLoading] = useState(false);
    const [recalcPreviewError, setRecalcPreviewError] = useState<string | null>(null);
    const [recalcResult, setRecalcResult] = useState<ProfileWeightRecalcReport | null>(null);
    const [lastResultToken, setLastResultToken] = useState<string | null>(null);

    if (flashRecalcConfirm && flashRecalcConfirm.confirmation_token !== lastConfirmToken) {
        setLastConfirmToken(flashRecalcConfirm.confirmation_token);
        setRecalcConfirm(flashRecalcConfirm);
        setSelectedRecalcPeriodIds(
            flashRecalcConfirm.periods.filter((p) => p.can_recalculate).map((p) => p.period_id),
        );
        setRecalcReason('');
        setRecalcPreviewError(null);
    }

    if (flashRecalcResult && flashRecalcResult.confirmation_token !== lastResultToken) {
        setLastResultToken(flashRecalcResult.confirmation_token);
        setRecalcResult(flashRecalcResult);
        setRecalcConfirm(null);
    }

    async function loadWeightRecalcPreview(profileId: number) {
        if (recalcPreviewLoading) return;
        setRecalcPreviewLoading(true);
        setRecalcPreviewError(null);
        try {
            const resp = await fetch(`/kpi/profiles/${profileId}/weights/recalculate-preview`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!resp.ok) {
                const payload = await resp.json().catch(() => null);
                const msg =
                    (payload && typeof payload.message === 'string' && payload.message) ||
                    `Gagal memuat pratinjau rekalkulasi (HTTP ${resp.status}).`;
                setRecalcPreviewError(msg);
                return;
            }
            const data = (await resp.json()) as WeightRecalcPreview;
            setRecalcConfirm(data);
            setSelectedRecalcPeriodIds(
                data.periods.filter((p) => p.can_recalculate).map((p) => p.period_id),
            );
            setRecalcReason('');
        } catch {
            setRecalcPreviewError('Tidak dapat terhubung ke server untuk memuat pratinjau bobot.');
        } finally {
            setRecalcPreviewLoading(false);
        }
    }

    function toggleRecalcPeriod(periodId: number) {
        setSelectedRecalcPeriodIds((prev) =>
            prev.includes(periodId) ? prev.filter((id) => id !== periodId) : [...prev, periodId],
        );
    }

    function handleConfirmRecalculate(e: FormEvent) {
        e.preventDefault();
        if (
            !recalcConfirm ||
            recalcBusy ||
            !canRunScoring ||
            recalcConfirm.is_stale ||
            selectedRecalcPeriodIds.length === 0
        ) {
            return;
        }
        setRecalcBusy(true);
        router.post(
            `/kpi/profiles/${recalcConfirm.profile_id}/weights/recalculate`,
            {
                expected_version: recalcConfirm.weight_version,
                period_ids_json: JSON.stringify(selectedRecalcPeriodIds),
                confirmation_token: recalcConfirm.confirmation_token,
                reason: recalcReason.trim() || null,
            },
            {
                preserveScroll: true,
                onFinish: () => setRecalcBusy(false),
            },
        );
    }

    // Local UI toggles (instant client-side interactivity like Livewire)
    const [showGuide, setShowGuide] = useState(false);
    const [profileSearch, setProfileSearch] = useState(filters.search);
    const [showExtraTemplates, setShowExtraTemplates] = useState(false);
    const [sourceFilter, setSourceFilter] = useState<string>(filters.source ?? '');
    const [showArchived, setShowArchived] = useState<boolean>(filters.showArchived);
    const [expandedFormulaIds, setExpandedFormulaIds] = useState<Record<number, boolean>>({});
    const [syncing, setSyncing] = useState(false);

    // Reset local filters when switching profile
    const [lastProfileId, setLastProfileId] = useState<number | null>(selectedProfile?.id ?? null);
    if ((selectedProfile?.id ?? null) !== lastProfileId) {
        setLastProfileId(selectedProfile?.id ?? null);
        setSourceFilter(filters.source ?? '');
        setShowArchived(filters.showArchived);
        setExpandedFormulaIds({});
    }

    // Filtered profiles for left directory (Blade parity: hide 0-emp extra templates unless toggled/searching)
    const filteredProfiles = useMemo(() => {
        const q = profileSearch.trim().toLowerCase();
        if (!q) return profiles;
        return profiles.filter(
            (p) =>
                p.display_name.toLowerCase().includes(q) ||
                p.name.toLowerCase().includes(q) ||
                p.code.toLowerCase().includes(q) ||
                p.job_family.toLowerCase().includes(q) ||
                (p.department_name ?? '').toLowerCase().includes(q),
        );
    }, [profiles, profileSearch]);

    const activeDeptProfiles = useMemo(
        () => filteredProfiles.filter((p) => p.covered_employees_count > 0),
        [filteredProfiles],
    );
    const extraTemplateProfiles = useMemo(
        () => filteredProfiles.filter((p) => p.covered_employees_count === 0),
        [filteredProfiles],
    );
    const visibleProfiles = useMemo(() => {
        if (profileSearch.trim() !== '' || showExtraTemplates || activeDeptProfiles.length === 0) {
            return filteredProfiles;
        }
        // Keep selected profile visible even if it's a 0-emp template
        if (
            selectedProfile &&
            selectedProfile.covered_employees_count === 0 &&
            !activeDeptProfiles.some((p) => p.id === selectedProfile.id)
        ) {
            return [...activeDeptProfiles, selectedProfile];
        }
        return activeDeptProfiles;
    }, [filteredProfiles, activeDeptProfiles, profileSearch, showExtraTemplates, selectedProfile]);

    // Active weights indexed by source_module
    const weightsBySource = useMemo(() => {
        const map: Record<SourceKey, { pct: number; pctStr: string; required: boolean }> = {
            hrd: { pct: 0, pctStr: '0', required: false },
            production: { pct: 0, pctStr: '0', required: false },
            qc: { pct: 0, pctStr: '0', required: false },
            ie: { pct: 0, pctStr: '0', required: false },
            hse: { pct: 0, pctStr: '0', required: false },
            five_s: { pct: 0, pctStr: '0', required: false },
        };
        for (const w of activeWeights) {
            const k = w.source_module as SourceKey;
            if (map[k]) {
                const pct = Number.parseFloat(w.weight_pct) || 0;
                map[k] = { pct, pctStr: formatPct(pct), required: w.is_required };
            }
        }
        return map;
    }, [activeWeights]);

    const activeWeightSum = useMemo(() => {
        const cents = SOURCE_MODULES.reduce(
            (acc, m) => acc + Math.round((weightsBySource[m.key]?.pct ?? 0) * 100),
            0,
        );
        return (cents / 100).toFixed(2);
    }, [weightsBySource]);

    // Partition indicators into active & archived + per-source counts & balance check
    const activeIndicatorsAll = useMemo(
        () => indicators.filter((i) => i.is_active),
        [indicators],
    );
    const archivedIndicatorsAll = useMemo(
        () => indicators.filter((i) => !i.is_active),
        [indicators],
    );

    const { indicatorCountsBySource, indicatorSumsBySource, unbalancedModules } = useMemo(() => {
        const counts: Record<string, number> = {};
        const sums: Record<string, number> = {};
        const unbalanced: Record<string, { label: string; sum: number }> = {};

        for (const src of SOURCE_MODULES) {
            const items = activeIndicatorsAll.filter((i) => i.source_module === src.key);
            counts[src.key] = items.length;
            const sumCents = items.reduce(
                (acc, it) => acc + Math.round((Number.parseFloat(it.weight_pct) || 0) * 100),
                0,
            );
            sums[src.key] = sumCents / 100;
            if (items.length > 0 && sumCents !== 10000) {
                unbalanced[src.key] = { label: src.shortLabel, sum: sumCents / 100 };
            }
        }
        return {
            indicatorCountsBySource: counts,
            indicatorSumsBySource: sums,
            unbalancedModules: unbalanced,
        };
    }, [activeIndicatorsAll]);

    const groupedActiveIndicators = useMemo(() => {
        return SOURCE_MODULES.filter((src) => !sourceFilter || sourceFilter === src.key)
            .map((src) => {
                const items = activeIndicatorsAll.filter((i) => i.source_module === src.key);
                const weightSum = indicatorSumsBySource[src.key] ?? 0;
                return {
                    source: src,
                    items,
                    weightSum,
                    isBalanced: Math.round(weightSum * 100) === 10000,
                };
            })
            .filter((g) => g.items.length > 0);
    }, [activeIndicatorsAll, sourceFilter, indicatorSumsBySource]);

    const filteredArchivedIndicators = useMemo(
        () =>
            sourceFilter
                ? archivedIndicatorsAll.filter((i) => i.source_module === sourceFilter)
                : archivedIndicatorsAll,
        [archivedIndicatorsAll, sourceFilter],
    );

    // Weight History grouped by version (for Drawer)
    const weightHistoryByVersion = useMemo(() => {
        const groups = new Map<number, WeightRow[]>();
        for (const row of allWeights) {
            const existing = groups.get(row.version) ?? [];
            existing.push(row);
            groups.set(row.version, existing);
        }
        return Array.from(groups.entries()).sort((a, b) => b[0] - a[0]);
    }, [allWeights]);

    // -------------------------------------------------------------------------
    // Modal 1: Create / Edit KPI Profile
    // -------------------------------------------------------------------------
    const [profileModal, setProfileModal] = useState<ProfileSummary | 'new' | null>(null);
    const [profBusy, setProfBusy] = useState(false);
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

    const filteredProfPositions = useMemo(() => {
        if (!profForm.department_id) return [];
        const did = Number(profForm.department_id);
        return positions.filter((p) => p.department_id === did);
    }, [positions, profForm.department_id]);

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
        setProfBusy(true);
        router.post(
            '/kpi/profiles',
            {
                id: profileModal && profileModal !== 'new' ? profileModal.id : null,
                code: profForm.code.trim().toUpperCase(),
                name: profForm.name.trim(),
                department_id: profForm.department_id ? Number(profForm.department_id) : null,
                position_id: profForm.position_id ? Number(profForm.position_id) : null,
                job_family: profForm.job_family.trim(),
                description: profForm.description.trim() || null,
                effective_date: profForm.effective_date || TODAY,
                is_active: profForm.is_active,
                reason: profForm.reason.trim() || null,
            },
            {
                preserveScroll: true,
                onFinish: () => setProfBusy(false),
                onSuccess: () => setProfileModal(null),
            },
        );
    }

    // -------------------------------------------------------------------------
    // Modal 2: Configure Source Weights (with 3 1-Click Factory Presets)
    // -------------------------------------------------------------------------
    const [showWeightModal, setShowWeightModal] = useState(false);
    const [showWeightHistoryDrawer, setShowWeightHistoryDrawer] = useState(false);
    const [weightEdits, setWeightEdits] = useState<
        Record<SourceKey, { weight: string; required: boolean }>
    >(WEIGHT_PRESETS.production);
    const [weightEffDate, setWeightEffDate] = useState(TODAY);
    const [weightNotes, setWeightNotes] = useState('');
    const [savingWeights, setSavingWeights] = useState(false);

    function openWeightModal() {
        const next: Record<SourceKey, { weight: string; required: boolean }> = {
            hrd: { weight: '20.00', required: true },
            production: { weight: '25.00', required: true },
            qc: { weight: '20.00', required: true },
            ie: { weight: '15.00', required: true },
            hse: { weight: '10.00', required: true },
            five_s: { weight: '10.00', required: true },
        };
        for (const src of SOURCE_MODULES) {
            const existing = activeWeights.find((w) => w.source_module === src.key);
            if (existing) {
                next[src.key] = {
                    weight: existing.weight_pct,
                    required: existing.is_required,
                };
            }
        }
        setWeightEdits(next);
        setWeightEffDate(earliestOpenPeriodStart);
        setWeightAutoRecalc(canRunScoring);
        setWeightNotes('');
        setShowWeightModal(true);
    }

    function applyWeightPreset(preset: 'production' | 'support' | 'non_production') {
        const src = WEIGHT_PRESETS[preset];
        setWeightEdits({
            hrd: { ...src.hrd },
            production: { ...src.production },
            qc: { ...src.qc },
            ie: { ...src.ie },
            hse: { ...src.hse },
            five_s: { ...src.five_s },
        });
    }

    const totalWeightCents = SOURCE_MODULES.reduce((acc, m) => {
        const val = Number.parseFloat(weightEdits[m.key]?.weight || '0');
        return acc + (Number.isFinite(val) ? Math.round(val * 100) : 0);
    }, 0);

    function handleSaveWeights(e: FormEvent) {
        e.preventDefault();
        if (!selectedProfile) return;
        setSavingWeights(true);
        const autoRecalc = canRunScoring && weightAutoRecalc;
        const pKey = autoRecalc
            ? `KPIW-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
            : undefined;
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
                auto_recalculate: autoRecalc,
                progress_key: pKey ?? null,
            },
            {
                preserveScroll: true,
                onFinish: () => setSavingWeights(false),
                onSuccess: (nextPage) => {
                    setShowWeightModal(false);
                    setWeightNotes('');
                    const nf = (nextPage.flash ?? {}) as Record<string, unknown>;
                    const activeKey =
                        typeof nf.kpiRecalcJobKey === 'string' && nf.kpiRecalcJobKey
                            ? nf.kpiRecalcJobKey
                            : pKey;
                    if (autoRecalc && activeKey) {
                        startDynPolling(
                            activeKey,
                            `Menyelaraskan Skor ${selectedProfile.code}`,
                        );
                    }
                },
            },
        );
    }

    // -------------------------------------------------------------------------
    // Modal 3: Create / Edit Indicator (Unified like Blade + Live 100% Preview)
    // -------------------------------------------------------------------------
    const [indicatorModal, setIndicatorModal] = useState<IndicatorRow | 'new' | null>(null);
    const [indBusy, setIndBusy] = useState(false);
    const [showAdvancedIndFormula, setShowAdvancedIndFormula] = useState(false);
    const [indForm, setIndForm] = useState({
        source_module: 'production',
        code: '',
        name: '',
        description: '',
        data_source: '',
        weight_pct: '20.00',
        min_score: '0.00',
        max_score: '100.00',
        applicable_position_id: '',
        effective_date: TODAY,
        is_active: true,
        formula_type: 'percentage',
        formula_expression: '(realisasi / target) * 100',
        parameters_json: '{\n  "cap_max": 100\n}',
        reason: '',
    });

    const profilePositions = useMemo(() => {
        if (selectedProfile?.department_id) {
            const deptPos = positions.filter(
                (p) => p.department_id === selectedProfile.department_id,
            );
            if (deptPos.length > 0) return deptPos;
        }
        return positions;
    }, [positions, selectedProfile]);

    function openIndicatorModal(target: IndicatorRow | 'new') {
        setShowAdvancedIndFormula(false);
        if (target === 'new') {
            const def = defaultFormulaTemplateForType('percentage');
            setIndForm({
                source_module: sourceFilter || 'production',
                code: '',
                name: '',
                description: '',
                data_source: '',
                weight_pct: '20.00',
                min_score: '0.00',
                max_score: '100.00',
                applicable_position_id: '',
                effective_date: earliestOpenPeriodStart,
                is_active: true,
                formula_type: 'percentage',
                formula_expression: def.expression,
                parameters_json: def.paramsJson,
                reason: '',
            });
        } else {
            setIndForm({
                source_module: target.source_module,
                code: target.code,
                name: target.name,
                description: target.description ?? '',
                data_source: target.data_source,
                weight_pct: target.weight_pct,
                min_score: target.min_score,
                max_score: target.max_score,
                applicable_position_id: target.applicable_position_id
                    ? String(target.applicable_position_id)
                    : '',
                effective_date: target.effective_date,
                is_active: target.is_active,
                formula_type: target.formula_type ?? 'percentage',
                formula_expression: target.formula_expression ?? '(realisasi / target) * 100',
                parameters_json: target.parameters_json ?? '{}',
                reason: '',
            });
        }
        setIndicatorModal(target);
    }

    const indicatorModulePreview = useMemo(() => {
        if (!indicatorModal) return null;
        const editingId = indicatorModal !== 'new' ? indicatorModal.id : null;
        const otherCents = activeIndicatorsAll
            .filter((i) => i.source_module === indForm.source_module && i.id !== editingId)
            .reduce((acc, i) => acc + Math.round((Number.parseFloat(i.weight_pct) || 0) * 100), 0);
        const curVal = Number.parseFloat(indForm.weight_pct);
        const curCents =
            indForm.is_active && Number.isFinite(curVal) && curVal > 0
                ? Math.round(curVal * 100)
                : 0;
        const projectedCents = otherCents + curCents;
        return {
            otherSum: otherCents / 100,
            projectedSum: projectedCents / 100,
            isExact100: projectedCents === 10000,
        };
    }, [indicatorModal, activeIndicatorsAll, indForm.source_module, indForm.weight_pct, indForm.is_active]);

    function handleSaveIndicator(e: FormEvent) {
        e.preventDefault();
        if (!selectedProfile || !indicatorModal) return;
        setIndBusy(true);
        const autoRecalc = canRunScoring;
        const pKey = autoRecalc
            ? `KPII-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
            : undefined;

        if (indicatorModal === 'new') {
            router.post(
                `/kpi/profiles/${selectedProfile.id}/indicators`,
                {
                    source_module: indForm.source_module,
                    code: indForm.code.trim().toUpperCase(),
                    name: indForm.name.trim(),
                    description: indForm.description.trim() || null,
                    data_source: indForm.data_source.trim(),
                    weight_pct: indForm.weight_pct,
                    min_score: indForm.min_score,
                    max_score: indForm.max_score,
                    applicable_position_id: indForm.applicable_position_id
                        ? Number(indForm.applicable_position_id)
                        : null,
                    effective_date: indForm.effective_date || earliestOpenPeriodStart,
                    is_active: true,
                    formula_type: indForm.formula_type,
                    formula_expression: indForm.formula_expression,
                    parameters_json: indForm.parameters_json || '{}',
                    change_notes: 'Inisialisasi formula awal versi 1.',
                    auto_recalculate: autoRecalc,
                    progress_key: pKey ?? null,
                },
                {
                    preserveScroll: true,
                    onFinish: () => setIndBusy(false),
                    onSuccess: (nextPage) => {
                        setIndicatorModal(null);
                        const nf = (nextPage.flash ?? {}) as Record<string, unknown>;
                        const activeKey =
                            typeof nf.kpiRecalcJobKey === 'string' && nf.kpiRecalcJobKey
                                ? nf.kpiRecalcJobKey
                                : pKey;
                        if (autoRecalc && activeKey) {
                            startDynPolling(
                                activeKey,
                                `Menyelaraskan Skor ${selectedProfile.code}`,
                            );
                        }
                    },
                },
            );
        } else {
            router.post(
                `/kpi/indicators/${indicatorModal.id}`,
                {
                    name: indForm.name.trim(),
                    description: indForm.description.trim() || null,
                    data_source: indForm.data_source.trim(),
                    weight_pct: indForm.weight_pct,
                    min_score: indForm.min_score,
                    max_score: indForm.max_score,
                    applicable_position_id: indForm.applicable_position_id
                        ? Number(indForm.applicable_position_id)
                        : null,
                    is_active: indForm.is_active,
                    reason: indForm.reason.trim(),
                    auto_recalculate: autoRecalc,
                    progress_key: pKey ?? null,
                },
                {
                    preserveScroll: true,
                    onFinish: () => setIndBusy(false),
                    onSuccess: (nextPage) => {
                        setIndicatorModal(null);
                        const nf = (nextPage.flash ?? {}) as Record<string, unknown>;
                        const activeKey =
                            typeof nf.kpiRecalcJobKey === 'string' && nf.kpiRecalcJobKey
                                ? nf.kpiRecalcJobKey
                                : pKey;
                        if (autoRecalc && activeKey) {
                            startDynPolling(
                                activeKey,
                                `Menyelaraskan Skor ${selectedProfile.code}`,
                            );
                        }
                    },
                },
            );
        }
    }

    // -------------------------------------------------------------------------
    // Modal 4: Visual No-Code Rule Builder ("Atur Cara Penilaian")
    // -------------------------------------------------------------------------
    const [formulaTarget, setFormulaTarget] = useState<IndicatorRow | null>(null);
    const [formulaBusy, setFormulaBusy] = useState(false);
    const [showAdvancedFormula, setShowAdvancedFormula] = useState(false);
    const [formulaForm, setFormulaForm] = useState({
        formula_type: 'percentage',
        formula_expression: '',
        parameters_json: '{}',
        effective_date: TODAY,
        change_notes: '',
    });
    const [visualRules, setVisualRules] = useState<VisualRuleFields>(() =>
        hydrateVisualRuleFields(null),
    );

    function openFormulaModal(ind: IndicatorRow) {
        const fType = ind.formula_type ?? 'percentage';
        const fExpr = ind.formula_expression ?? defaultFormulaTemplateForType(fType).expression;
        const hydrated = hydrateVisualRuleFields(ind.parameters_json);
        const formattedJson = prettyJson(ind.parameters_json) || '{}';

        setFormulaTarget(ind);
        setVisualRules(hydrated);
        setFormulaForm({
            formula_type: fType,
            formula_expression: fExpr,
            parameters_json: formattedJson,
            effective_date: earliestOpenPeriodStart,
            change_notes: '',
        });
        setShowAdvancedFormula(false);
    }

    function updateVisualRule(patch: Partial<VisualRuleFields>) {
        if (!formulaTarget) return;
        const nextRules = { ...visualRules, ...patch };
        setVisualRules(nextRules);
        const synced = syncVisualRuleToFormula(
            formulaForm.formula_type,
            formulaTarget.code,
            nextRules,
            formulaForm.formula_expression,
        );
        setFormulaForm((prev) => ({
            ...prev,
            formula_expression: synced.expression,
            parameters_json: synced.parametersJson,
        }));
    }

    function handleFormulaTypeChange(nextType: string) {
        if (!formulaTarget) return;
        const def = defaultFormulaTemplateForType(nextType);
        const baseExpr =
            formulaForm.formula_expression.trim() === ''
                ? def.expression
                : formulaForm.formula_expression;
        const synced = syncVisualRuleToFormula(nextType, formulaTarget.code, visualRules, baseExpr);
        setFormulaForm((prev) => ({
            ...prev,
            formula_type: nextType,
            formula_expression: synced.expression,
            parameters_json: synced.parametersJson,
        }));
    }

    const formulaPreviewLines = useMemo(() => {
        if (!formulaTarget) return [];
        return buildFormulaPreviewLines(
            formulaForm.formula_type,
            formulaTarget.code,
            visualRules,
            smvEnabled,
        );
    }, [formulaTarget, formulaForm.formula_type, visualRules, smvEnabled]);

    function handlePublishFormula(e: FormEvent) {
        e.preventDefault();
        if (!formulaTarget) return;
        setFormulaBusy(true);
        const autoRecalc = canRunScoring;
        const pKey = autoRecalc
            ? `KPIF-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
            : undefined;
        router.post(
            `/kpi/indicators/${formulaTarget.id}/formulas`,
            {
                ...formulaForm,
                auto_recalculate: autoRecalc,
                progress_key: pKey ?? null,
            },
            {
                preserveScroll: true,
                onFinish: () => setFormulaBusy(false),
                onSuccess: (nextPage) => {
                    setFormulaTarget(null);
                    const nf = (nextPage.flash ?? {}) as Record<string, unknown>;
                    const activeKey =
                        typeof nf.kpiRecalcJobKey === 'string' && nf.kpiRecalcJobKey
                            ? nf.kpiRecalcJobKey
                            : pKey;
                    if (autoRecalc && activeKey) {
                        startDynPolling(
                            activeKey,
                            `Menyelaraskan Skor ${selectedProfile?.code ?? 'KPI'}`,
                        );
                    }
                },
            },
        );
    }

    // -------------------------------------------------------------------------
    // Navigation & Sync Helpers
    // -------------------------------------------------------------------------
    function selectProfile(pid: number) {
        router.get(
            '/kpi',
            { profile_id: pid },
            { preserveScroll: true, preserveState: true },
        );
    }

    function openFormulaHistoryDrawer(indicatorId: number) {
        router.get(
            '/kpi',
            {
                profile_id: selectedProfile?.id,
                history_indicator_id: indicatorId,
            },
            { preserveScroll: true, preserveState: true },
        );
    }

    function closeFormulaHistoryDrawer() {
        router.get(
            '/kpi',
            { profile_id: selectedProfile?.id },
            { preserveScroll: true, preserveState: true },
        );
    }

    const historyIndicator = useMemo(
        () =>
            filters.historyIndicatorId
                ? indicators.find((i) => i.id === filters.historyIndicatorId) ?? null
                : null,
        [indicators, filters.historyIndicatorId],
    );

    function handleSyncSimplified() {
        setSyncing(true);
        const autoRecalc = canRunScoring;
        const pKey = autoRecalc
            ? `KPIS-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
            : undefined;
        router.post(
            '/kpi/sync-simplified',
            {
                auto_recalculate: autoRecalc,
                progress_key: pKey ?? null,
            },
            {
                preserveScroll: true,
                onFinish: () => setSyncing(false),
                onSuccess: (nextPage) => {
                    const nf = (nextPage.flash ?? {}) as Record<string, unknown>;
                    const activeKey =
                        typeof nf.kpiRecalcJobKey === 'string' && nf.kpiRecalcJobKey
                            ? nf.kpiRecalcJobKey
                            : pKey;
                    if (autoRecalc && activeKey) {
                        startDynPolling(activeKey, 'Menyelaraskan Seluruh Profil KPI');
                    }
                },
            },
        );
    }

    const formulaCodeUpper = (formulaTarget?.code ?? '').toUpperCase();

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Konfigurasi KPI & Aturan Penilaian — EPMS" />
            <AppHeader active="kpi" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                {/* Header */}
                <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-xl sm:text-2xl font-semibold tracking-[-0.015em] text-slate-900">
                                Konfigurasi KPI &amp; Aturan Penilaian
                            </h1>
                            <span className="inline-flex items-center rounded-md border border-[#D8E5F8] bg-[#EEF4FC] px-2 py-0.5 text-[11px] font-semibold text-[#1E4D8C] whitespace-nowrap">
                                {smvEnabled ? 'Mode SMV' : 'Mode Line Non-SMV'}
                            </span>
                        </div>
                        <p className="mt-1 text-xs sm:text-sm text-slate-500">
                            Atur pembagian bobot nilai akhir (total 100%) dan aspek penilaian
                            otomatis untuk setiap departemen PT YoungHyun Star.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2 shrink-0 self-start lg:self-center">
                        <button
                            type="button"
                            onClick={() => setShowGuide((v) => !v)}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-[#C7DCF5] bg-[#EEF4FC] px-3 py-2 text-xs font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] transition-colors cursor-pointer whitespace-nowrap"
                        >
                            <HelpCircle className="w-4 h-4 shrink-0" aria-hidden="true" />
                            <span>{showGuide ? 'Tutup Panduan' : 'Cara Kerja KPI'}</span>
                        </button>

                        {canManage && (
                            <button
                                type="button"
                                disabled={syncing}
                                onClick={handleSyncSimplified}
                                className="inline-flex items-center gap-1.5 rounded-lg border border-[#E4E7EC] bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-60 transition-colors cursor-pointer whitespace-nowrap"
                            >
                                <RefreshCw
                                    className={`w-3.5 h-3.5 shrink-0 ${syncing ? 'animate-spin' : ''}`}
                                    aria-hidden="true"
                                />
                                <span>
                                    {syncing ? 'Menyinkronkan...' : 'Sinkronkan Profil Standar'}
                                </span>
                            </button>
                        )}

                        {canManage && (
                            <button
                                type="button"
                                onClick={() => openProfileModal('new')}
                                className="inline-flex items-center gap-1.5 rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] transition-colors cursor-pointer whitespace-nowrap"
                            >
                                <Plus className="w-4 h-4 shrink-0" aria-hidden="true" />
                                <span>Buat Profil KPI Baru</span>
                            </button>
                        )}
                    </div>
                </div>

                {/* Toast & Validation Alerts (hide redundant inline toast when detailed recalc result panel is visible) */}
                {toast && !recalcResult && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-900">
                        <p className="font-semibold">{toast}</p>
                        {syncSummary && (
                            <p className="mt-1 text-[11px] text-emerald-800">
                                Mode: {syncSummary.smv_enabled ? 'SMV' : 'Line Non-SMV'} · Profil
                                dipindai: {syncSummary.profiles_scanned} · Diperbarui:{' '}
                                {syncSummary.profiles_updated} · Indikator baru:{' '}
                                {syncSummary.indicators_created} · Diperbarui:{' '}
                                {syncSummary.indicators_updated} · Dinonaktifkan:{' '}
                                {syncSummary.indicators_deactivated}
                            </p>
                        )}
                    </div>
                )}

                {flashError && (
                    <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-800 flex items-start gap-2.5">
                        <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5 text-red-600" aria-hidden="true" />
                        <p className="font-semibold">{flashError}</p>
                    </div>
                )}

                {dynSyncBanner && (
                    <div
                        className={`rounded-xl border px-4 py-3 text-xs font-medium flex items-center justify-between gap-3 ${
                            dynSyncBanner.tone === 'success'
                                ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
                                : 'border-red-200 bg-red-50 text-red-800'
                        }`}
                    >
                        <div className="flex items-start gap-2">
                            {dynSyncBanner.tone === 'success' ? (
                                <CheckCircle2
                                    className="w-4 h-4 shrink-0 mt-0.5 text-emerald-600"
                                    aria-hidden="true"
                                />
                            ) : (
                                <AlertTriangle
                                    className="w-4 h-4 shrink-0 mt-0.5 text-red-600"
                                    aria-hidden="true"
                                />
                            )}
                            <span>{dynSyncBanner.text}</span>
                        </div>
                        <button
                            type="button"
                            onClick={() => setDynSyncBanner(null)}
                            className="text-slate-400 hover:text-slate-700 cursor-pointer"
                            aria-label="Tutup status sinkronisasi"
                        >
                            <X className="w-4 h-4" aria-hidden="true" />
                        </button>
                    </div>
                )}

                {recalcPreviewError && (
                    <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-800 flex items-center justify-between gap-3">
                        <div className="flex items-start gap-2">
                            <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5 text-red-600" aria-hidden="true" />
                            <span>{recalcPreviewError}</span>
                        </div>
                        <button
                            type="button"
                            onClick={() => setRecalcPreviewError(null)}
                            className="text-red-500 hover:text-red-700 cursor-pointer"
                            aria-label="Tutup pesan error pratinjau"
                        >
                            <X className="w-4 h-4" aria-hidden="true" />
                        </button>
                    </div>
                )}

                {recalcResult && (
                    <div
                        className={`rounded-xl border p-4 space-y-3 ${
                            recalcResult.failed_periods === 0
                                ? 'border-emerald-200 bg-emerald-50/70'
                                : 'border-red-200 bg-red-50/70'
                        }`}
                    >
                        <div className="flex items-start justify-between gap-3">
                            <div className="flex items-start gap-2.5">
                                {recalcResult.failed_periods === 0 ? (
                                    <CheckCircle2
                                        className="w-4 h-4 shrink-0 mt-0.5 text-emerald-600"
                                        aria-hidden="true"
                                    />
                                ) : (
                                    <ShieldAlert
                                        className="w-4 h-4 shrink-0 mt-0.5 text-red-600"
                                        aria-hidden="true"
                                    />
                                )}
                                <div>
                                    <p
                                        className={`text-xs font-semibold ${
                                            recalcResult.failed_periods === 0
                                                ? 'text-emerald-900'
                                                : 'text-red-900'
                                        }`}
                                    >
                                        {recalcResult.failed_periods === 0
                                            ? `Rekalkulasi Bobot ${recalcResult.profile_code} v${recalcResult.weight_version} Berhasil`
                                            : `Rekalkulasi Bobot ${recalcResult.profile_code} v${recalcResult.weight_version} Selesai dengan Kegagalan`}
                                    </p>
                                    <p className="mt-0.5 text-[11px] text-slate-600">
                                        Efektif {formatIdDate(recalcResult.effective_date)} ·{' '}
                                        <strong>{recalcResult.succeeded_periods}</strong> periode berhasil ·{' '}
                                        <strong>{recalcResult.failed_periods}</strong> gagal ·{' '}
                                        <strong>{recalcResult.total_employees_recalculated}</strong> karyawan
                                        diperbarui (snapshot baru ditambahkan, snapshot lama tetap utuh).
                                    </p>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => setRecalcResult(null)}
                                className="text-slate-400 hover:text-slate-700 cursor-pointer"
                                aria-label="Tutup ringkasan rekalkulasi"
                            >
                                <X className="w-4 h-4" aria-hidden="true" />
                            </button>
                        </div>

                        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                            <table className="w-full text-left text-xs">
                                <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-3 py-2">Periode</th>
                                        <th className="px-3 py-2">Run ID</th>
                                        <th className="px-3 py-2 text-right">Diproses</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2">Keterangan</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {recalcResult.outcomes.map((o) => (
                                        <tr key={o.period_id}>
                                            <td className="px-3 py-2">
                                                <span className="font-semibold text-slate-900">
                                                    {o.period_name}
                                                </span>{' '}
                                                <span className="font-mono text-[11px] text-slate-500">
                                                    ({o.period_code})
                                                </span>
                                            </td>
                                            <td className="px-3 py-2 font-mono text-[11px] text-slate-600">
                                                {o.run_id}
                                            </td>
                                            <td className="px-3 py-2 text-right font-mono tabular-nums text-slate-800">
                                                {o.total_processed} ({o.complete_count} lengkap,{' '}
                                                {o.pending_count} pending)
                                            </td>
                                            <td className="px-3 py-2">
                                                <span
                                                    className={`inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold ${
                                                        o.status === 'success'
                                                            ? 'bg-emerald-50 text-emerald-700'
                                                            : 'bg-red-50 text-red-700'
                                                    }`}
                                                >
                                                    {o.status === 'success' ? 'Berhasil' : 'Gagal'}
                                                </span>
                                            </td>
                                            <td className="px-3 py-2 text-slate-600">
                                                {o.error ??
                                                    (o.complete_count === 0 && o.pending_count > 0
                                                        ? `Snapshot baru tersimpan (${o.pending_count} karyawan berstatus pending karena data sumber wajib belum lengkap).`
                                                        : o.pending_count > 0
                                                          ? `${o.complete_count} final score & ${o.pending_count} status pending diperbarui; snapshot baru tersimpan.`
                                                          : `Seluruh ${o.complete_count} final score & snapshot baru tersimpan.`)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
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

                {/* Collapsible Plain-Language 3-Step Guide */}
                {showGuide && (
                    <div className="rounded-xl border border-[#C7DCF5] bg-[#EEF4FC]/70 p-4">
                        <div className="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs text-slate-700">
                            <div className="flex items-start gap-2.5">
                                <span className="h-6 w-6 rounded-full bg-[#1E4D8C] text-white font-semibold flex items-center justify-center shrink-0">
                                    1
                                </span>
                                <div>
                                    <p className="font-semibold text-slate-900">
                                        Pilih Departemen di Kiri
                                    </p>
                                    <p className="mt-0.5 text-slate-600">
                                        Tiap departemen punya komposisi bobot berbeda. Departemen
                                        non-produksi (mis. <em>Security, Office, Driver</em>) tidak
                                        memakai penilaian mesin/IE (0%).
                                    </p>
                                </div>
                            </div>
                            <div className="flex items-start gap-2.5">
                                <span className="h-6 w-6 rounded-full bg-[#1E4D8C] text-white font-semibold flex items-center justify-center shrink-0">
                                    2
                                </span>
                                <div>
                                    <p className="font-semibold text-slate-900">
                                        Nilai Akhir = Gabungan 6 Sumber (100%)
                                    </p>
                                    <p className="mt-0.5 text-slate-600">
                                        Skor tiap sumber (0–100) dikalikan bobotnya lalu
                                        dijumlahkan. Jika sumber <strong>Wajib Diisi</strong> belum
                                        ada datanya, status tetap <strong>PENDING</strong> (tidak
                                        dinilai 0).
                                    </p>
                                </div>
                            </div>
                            <div className="flex items-start gap-2.5">
                                <span className="h-6 w-6 rounded-full bg-[#1E4D8C] text-white font-semibold flex items-center justify-center shrink-0">
                                    3
                                </span>
                                <div>
                                    <p className="font-semibold text-slate-900">
                                        Perubahan Aman untuk Histori
                                    </p>
                                    <p className="mt-0.5 text-slate-600">
                                        Setiap kali bobot atau rumus diubah, sistem menyimpan versi
                                        baru mulai tanggal efektifnya — nilai periode bulan lalu
                                        tidak pernah ikut berubah.
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                )}

                {/* Split Workspace */}
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                    {/* Left Department Profile List */}
                    <div className="lg:col-span-4 xl:col-span-3 bg-white rounded-xl border border-[#E4E7EC] overflow-hidden">
                        <div className="p-3.5 border-b border-slate-100 space-y-2.5">
                            <div className="flex items-center justify-between">
                                <span className="text-xs font-semibold text-slate-800">
                                    Pilih Departemen
                                </span>
                                <span className="text-[11px] text-slate-500 tabular-nums">
                                    {visibleProfiles.length} profil
                                </span>
                            </div>
                            <div className="flex items-center rounded-lg border border-[#CBD2DC] bg-white px-2.5 focus-within:border-[#1E4D8C] focus-within:ring-2 focus-within:ring-[#1E4D8C]/15">
                                <Search
                                    className="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0"
                                    aria-hidden="true"
                                />
                                <input
                                    type="text"
                                    value={profileSearch}
                                    onChange={(e) => setProfileSearch(e.target.value)}
                                    placeholder="Cari departemen..."
                                    className="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none"
                                />
                            </div>
                        </div>

                        <div className="epms-scroll-thin divide-y divide-slate-100 max-h-[640px] overflow-y-auto">
                            {visibleProfiles.map((prof) => {
                                const isSelected = selectedProfile?.id === prof.id;
                                return (
                                    <button
                                        key={prof.id}
                                        type="button"
                                        onClick={() => selectProfile(prof.id)}
                                        className={`w-full text-left px-3.5 py-3 transition-colors cursor-pointer ${
                                            isSelected
                                                ? 'bg-[#1E4D8C] text-white'
                                                : 'hover:bg-slate-50 text-slate-800'
                                        }`}
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <p
                                                className={`text-xs font-semibold truncate ${
                                                    isSelected ? 'text-white' : 'text-slate-900'
                                                }`}
                                            >
                                                {prof.display_name}
                                            </p>
                                            {prof.covered_employees_count > 0 ? (
                                                <span
                                                    className={`text-[10px] font-semibold px-2 py-0.5 rounded-full shrink-0 tabular-nums ${
                                                        isSelected
                                                            ? 'bg-white/15 text-emerald-200 ring-1 ring-white/25'
                                                            : 'bg-emerald-50 text-emerald-700'
                                                    }`}
                                                >
                                                    {prof.covered_employees_count.toLocaleString('id-ID')}{' '}
                                                    org
                                                </span>
                                            ) : (
                                                <span
                                                    className={`text-[10px] px-1.5 py-0.5 rounded-full shrink-0 ${
                                                        isSelected
                                                            ? 'bg-white/15 text-blue-100'
                                                            : 'bg-slate-100 text-slate-500'
                                                    }`}
                                                >
                                                    Template
                                                </span>
                                            )}
                                        </div>
                                        <div
                                            className={`mt-1 flex items-center justify-between gap-2 text-[11px] ${
                                                isSelected ? 'text-blue-100/90' : 'text-slate-500'
                                            }`}
                                        >
                                            <span className="font-mono text-[10px] truncate">
                                                {prof.code}
                                            </span>
                                            <span className="shrink-0 tabular-nums">
                                                {prof.indicators_count} aspek
                                            </span>
                                        </div>
                                    </button>
                                );
                            })}
                            {visibleProfiles.length === 0 && (
                                <div className="p-6 text-center text-xs text-slate-500">
                                    Departemen tidak ditemukan.
                                </div>
                            )}
                        </div>

                        {extraTemplateProfiles.length > 0 && profileSearch.trim() === '' && (
                            <div className="p-2.5 border-t border-slate-100 bg-slate-50/70">
                                <button
                                    type="button"
                                    onClick={() => setShowExtraTemplates((v) => !v)}
                                    className="w-full text-center text-[11px] font-medium text-slate-600 hover:text-slate-900 py-1 cursor-pointer"
                                >
                                    {showExtraTemplates
                                        ? 'Sembunyikan template tambahan (0 org)'
                                        : `Lihat ${extraTemplateProfiles.length} template tambahan lainnya`}
                                </button>
                            </div>
                        )}
                    </div>

                    {/* Right Selected Profile Detail */}
                    <div className="lg:col-span-8 xl:col-span-9 space-y-5 min-w-0">
                        {selectedProfile ? (
                            <>
                                {/* Profile Overview Card */}
                                <div className="bg-white rounded-xl border border-[#E4E7EC] p-5">
                                    <div className="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
                                        <div className="min-w-0">
                                            <div className="flex items-center gap-2 flex-wrap">
                                                <h2 className="text-lg font-semibold tracking-[-0.01em] text-slate-900">
                                                    {selectedProfile.display_name}
                                                </h2>
                                                <span className="font-mono text-[11px] font-medium px-2 py-0.5 rounded bg-slate-100 text-slate-600">
                                                    {selectedProfile.code}
                                                </span>
                                                <span
                                                    className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ${
                                                        selectedProfile.is_active
                                                            ? 'bg-emerald-50 text-emerald-700'
                                                            : 'bg-slate-100 text-slate-500'
                                                    }`}
                                                >
                                                    {selectedProfile.is_active
                                                        ? 'Aktif'
                                                        : 'Nonaktif'}
                                                </span>
                                            </div>
                                            {selectedProfile.description && (
                                                <p className="mt-1.5 text-xs text-slate-600 leading-relaxed">
                                                    {selectedProfile.description}
                                                </p>
                                            )}

                                            <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-slate-500">
                                                {selectedProfile.covered_employees_count > 0 &&
                                                    (selectedProfile.department_id &&
                                                    selectedProfile.code !== 'KPI-SEWING' ? (
                                                        <Link
                                                            href={`/employees?department_id=${selectedProfile.department_id}&status=active`}
                                                            className="inline-flex items-center gap-1 font-medium text-[#1E4D8C] hover:underline"
                                                        >
                                                            <Users
                                                                className="w-3.5 h-3.5"
                                                                aria-hidden="true"
                                                            />
                                                            <span>
                                                                Berlaku untuk{' '}
                                                                {selectedProfile.covered_employees_count.toLocaleString(
                                                                    'id-ID',
                                                                )}{' '}
                                                                karyawan aktif →
                                                            </span>
                                                        </Link>
                                                    ) : (
                                                        <span className="inline-flex items-center gap-1 font-medium text-slate-700">
                                                            <Users
                                                                className="w-3.5 h-3.5 text-emerald-600"
                                                                aria-hidden="true"
                                                            />
                                                            <span>
                                                                Berlaku untuk{' '}
                                                                {selectedProfile.covered_employees_count.toLocaleString(
                                                                    'id-ID',
                                                                )}{' '}
                                                                karyawan aktif
                                                            </span>
                                                        </span>
                                                    ))}
                                                <span>
                                                    Mulai berlaku:{' '}
                                                    <strong className="text-slate-800">
                                                        {formatIdDate(
                                                            selectedProfile.effective_date,
                                                        )}
                                                    </strong>
                                                </span>
                                                <span>
                                                    Revisi:{' '}
                                                    <strong className="text-slate-800">
                                                        Versi {selectedProfile.version}
                                                    </strong>
                                                </span>
                                            </div>
                                        </div>

                                        {canManage && (
                                            <button
                                                type="button"
                                                onClick={() => openProfileModal(selectedProfile)}
                                                className="inline-flex items-center gap-1.5 rounded-lg border border-[#CBD2DC] bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer shrink-0 whitespace-nowrap"
                                            >
                                                <Pencil className="w-3.5 h-3.5" aria-hidden="true" />
                                                Edit Profil
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {/* Card 1: Visual 100% Weight Breakdown */}
                                <div className="bg-white rounded-xl border border-[#E4E7EC] p-5 space-y-4">
                                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                        <div>
                                            <h3 className="text-sm font-semibold text-slate-900">
                                                1. Pembagian Bobot Nilai Akhir (Total 100%)
                                            </h3>
                                            <p className="text-xs text-slate-500 mt-0.5">
                                                Menentukan seberapa besar pengaruh masing-masing
                                                departemen penilai terhadap skor akhir karyawan.
                                            </p>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2 shrink-0">
                                            <button
                                                type="button"
                                                onClick={() => setShowWeightHistoryDrawer(true)}
                                                className="inline-flex items-center gap-1.5 rounded-lg border border-[#E4E7EC] bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer whitespace-nowrap"
                                            >
                                                <History
                                                    className="w-3.5 h-3.5"
                                                    aria-hidden="true"
                                                />
                                                Riwayat
                                            </button>
                                            {canManage && canRunScoring && activeWeights.length > 0 && (
                                                <button
                                                    type="button"
                                                    disabled={recalcPreviewLoading}
                                                    onClick={() =>
                                                        loadWeightRecalcPreview(selectedProfile.id)
                                                    }
                                                    className="inline-flex items-center gap-1.5 rounded-lg border border-[#C7DCF5] bg-[#EEF4FC] px-3 py-1.5 text-xs font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] disabled:opacity-60 cursor-pointer whitespace-nowrap"
                                                >
                                                    <Calculator
                                                        className={`w-3.5 h-3.5 ${recalcPreviewLoading ? 'animate-pulse' : ''}`}
                                                        aria-hidden="true"
                                                    />
                                                    {recalcPreviewLoading
                                                        ? 'Memeriksa Dampak...'
                                                        : 'Rekalkulasi Dampak'}
                                                </button>
                                            )}
                                            {canManage && (
                                                <button
                                                    type="button"
                                                    onClick={openWeightModal}
                                                    className="inline-flex items-center gap-1.5 rounded-lg bg-[#1E4D8C] px-3 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer whitespace-nowrap"
                                                >
                                                    <SlidersHorizontal
                                                        className="w-3.5 h-3.5"
                                                        aria-hidden="true"
                                                    />
                                                    Ubah Bobot
                                                </button>
                                            )}
                                        </div>
                                    </div>

                                    {/* Stacked Horizontal 100% Proportion Bar */}
                                    <div>
                                        <div className="h-3.5 w-full rounded-full bg-slate-100 overflow-hidden flex gap-0.5">
                                            {SOURCE_MODULES.map((src) => {
                                                const info = weightsBySource[src.key];
                                                if (info.pct <= 0) return null;
                                                return (
                                                    <div
                                                        key={src.key}
                                                        className={`h-full ${src.barColorClass} transition-all`}
                                                        style={{ width: `${info.pct}%` }}
                                                        title={`${src.shortLabel}: ${info.pctStr}%`}
                                                    />
                                                );
                                            })}
                                        </div>
                                        <div className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-slate-600">
                                            {SOURCE_MODULES.map((src) => {
                                                const info = weightsBySource[src.key];
                                                if (info.pct <= 0) return null;
                                                return (
                                                    <span
                                                        key={src.key}
                                                        className="inline-flex items-center gap-1.5"
                                                    >
                                                        <span
                                                            className={`h-2.5 w-2.5 rounded-sm ${src.barColorClass}`}
                                                        />
                                                        <span>
                                                            {src.shortLabel}{' '}
                                                            <strong className="tabular-nums">
                                                                {info.pctStr}%
                                                            </strong>
                                                        </span>
                                                    </span>
                                                );
                                            })}
                                        </div>
                                    </div>

                                    {/* 6 Plain-Language Source Cards */}
                                    <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3">
                                        {SOURCE_MODULES.map((src) => {
                                            const info = weightsBySource[src.key];
                                            const isUnused = info.pct <= 0;
                                            const srcIndCount =
                                                indicatorCountsBySource[src.key] ?? 0;
                                            return (
                                                <div
                                                    key={src.key}
                                                    className={`rounded-xl border p-3.5 transition ${
                                                        isUnused
                                                            ? 'border-slate-200/70 bg-slate-50/40 opacity-70'
                                                            : 'border-[#E4E7EC] bg-white hover:border-[#CBD2DC]'
                                                    }`}
                                                >
                                                    <div className="flex items-start justify-between gap-2">
                                                        <div className="flex items-center gap-2 min-w-0">
                                                            <span
                                                                className={`h-2.5 w-2.5 rounded-full shrink-0 ${
                                                                    isUnused
                                                                        ? 'bg-slate-300'
                                                                        : src.barColorClass
                                                                }`}
                                                            />
                                                            <span className="text-xs font-semibold text-slate-900 truncate">
                                                                {src.shortLabel}
                                                            </span>
                                                        </div>
                                                        <span
                                                            className={`text-[10px] font-medium px-2 py-0.5 rounded-full shrink-0 ${
                                                                isUnused
                                                                    ? 'bg-slate-100 text-slate-500'
                                                                    : info.required
                                                                      ? 'bg-[#EEF4FC] text-[#1E4D8C]'
                                                                      : 'bg-amber-50 text-amber-700'
                                                            }`}
                                                        >
                                                            {isUnused
                                                                ? 'Tidak Dinilai'
                                                                : info.required
                                                                  ? 'Wajib'
                                                                  : 'Opsional (>0%)'}
                                                        </span>
                                                    </div>
                                                    <div className="mt-2 flex items-baseline justify-between gap-2">
                                                        <p
                                                            className={`text-2xl font-bold tracking-tight tabular-nums ${
                                                                isUnused
                                                                    ? 'text-slate-400'
                                                                    : 'text-slate-900'
                                                            }`}
                                                        >
                                                            {info.pctStr}%
                                                        </p>
                                                        {!isUnused && (
                                                            <span className="text-[11px] text-slate-500 tabular-nums">
                                                                {srcIndCount > 0
                                                                    ? `${srcIndCount} indikator aktif`
                                                                    : 'Standar sistem'}
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="mt-1 text-[11px] text-slate-500 leading-snug">
                                                        {src.plainDescription(smvEnabled)}
                                                    </p>
                                                </div>
                                            );
                                        })}
                                    </div>

                                    <div className="rounded-lg bg-slate-50 border border-[#E4E7EC] px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                                        <span>
                                            <strong>Aturan Adil:</strong> Jika sumber bertanda{' '}
                                            <em className="pr-0.5">Wajib Diisi</em> belum lengkap datanya, nilai
                                            karyawan berstatus <strong>PENDING</strong> (tidak
                                            pernah dianggap 0).
                                        </span>
                                        <span className="font-semibold text-emerald-700 tabular-nums shrink-0">
                                            Total Bobot: {activeWeightSum}%
                                        </span>
                                    </div>
                                </div>

                                {/* Card 2: Plain-Language Active Indicators & Formulas (Grouped by Module) */}
                                <div className="bg-white rounded-xl border border-[#E4E7EC] overflow-hidden">
                                    <div className="px-5 py-4 border-b border-[#E4E7EC] flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                        <div>
                                            <h3 className="text-sm font-semibold text-slate-900">
                                                2. Rincian Aspek yang Dinilai (
                                                {activeIndicatorsAll.length} Indikator Aktif)
                                            </h3>
                                            <p className="text-xs text-slate-500 mt-0.5">
                                                Setiap indikator dihitung otomatis dari data
                                                operasional aktual — indikator lama yang telah
                                                diganti tersimpan aman di arsip.
                                            </p>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2 shrink-0 self-start sm:self-center">
                                            {archivedIndicatorsAll.length > 0 && (
                                                <button
                                                    type="button"
                                                    onClick={() => setShowArchived((v) => !v)}
                                                    className={`inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors cursor-pointer whitespace-nowrap ${
                                                        showArchived
                                                            ? 'border-slate-800 bg-slate-100 text-slate-900'
                                                            : 'border-[#E4E7EC] bg-white text-slate-600 hover:bg-slate-50'
                                                    }`}
                                                >
                                                    <Archive
                                                        className="w-3.5 h-3.5"
                                                        aria-hidden="true"
                                                    />
                                                    <span>
                                                        {showArchived
                                                            ? 'Sembunyikan Arsip'
                                                            : `Arsip Lama (${archivedIndicatorsAll.length})`}
                                                    </span>
                                                </button>
                                            )}
                                            {canManage && (
                                                <button
                                                    type="button"
                                                    onClick={() => openIndicatorModal('new')}
                                                    className="inline-flex items-center gap-1.5 rounded-lg bg-[#1E4D8C] px-3 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer whitespace-nowrap"
                                                >
                                                    <Plus
                                                        className="w-3.5 h-3.5"
                                                        aria-hidden="true"
                                                    />
                                                    Tambah Indikator
                                                </button>
                                            )}
                                        </div>
                                    </div>

                                    {Object.keys(unbalancedModules).length > 0 && (
                                        <div className="px-5 py-2.5 bg-amber-50 border-b border-amber-200 flex items-start gap-2 text-xs text-amber-900">
                                            <AlertTriangle
                                                className="w-4 h-4 text-amber-600 shrink-0 mt-0.5"
                                                aria-hidden="true"
                                            />
                                            <div>
                                                <span className="font-semibold">
                                                    Total bobot internal modul belum 100%:
                                                </span>
                                                {Object.entries(unbalancedModules).map(
                                                    ([modKey, modWarn]) => (
                                                        <span
                                                            key={modKey}
                                                            className="inline-flex items-center gap-1 ml-1 px-1.5 py-0.5 rounded bg-amber-100 font-medium tabular-nums"
                                                        >
                                                            {modWarn.label} (
                                                            {formatPct(modWarn.sum)}%)
                                                        </span>
                                                    ),
                                                )}{' '}
                                                — sesuaikan bobot indikator aktif di modul tersebut
                                                agar tepat 100%.
                                            </div>
                                        </div>
                                    )}

                                    {/* Source Filter Pills with Active Counts */}
                                    <div className="px-5 py-3 bg-slate-50/70 border-b border-slate-100 flex items-center gap-1.5 overflow-x-auto">
                                        <button
                                            type="button"
                                            onClick={() => setSourceFilter('')}
                                            className={`rounded-full px-3 py-1 text-xs font-medium whitespace-nowrap transition-colors cursor-pointer ${
                                                sourceFilter === ''
                                                    ? 'bg-[#1E4D8C] text-white'
                                                    : 'bg-white border border-[#E4E7EC] text-slate-600 hover:bg-slate-100'
                                            }`}
                                        >
                                            Semua ({activeIndicatorsAll.length})
                                        </button>
                                        {SOURCE_MODULES.map((src) => {
                                            const srcCnt = indicatorCountsBySource[src.key] ?? 0;
                                            const srcWeight = weightsBySource[src.key]?.pct ?? 0;
                                            const isModUnbalanced = Boolean(
                                                unbalancedModules[src.key],
                                            );
                                            if (srcCnt === 0 && srcWeight <= 0) return null;
                                            return (
                                                <button
                                                    key={src.key}
                                                    type="button"
                                                    onClick={() => setSourceFilter(src.key)}
                                                    className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium whitespace-nowrap transition-colors cursor-pointer ${
                                                        sourceFilter === src.key
                                                            ? 'bg-[#1E4D8C] text-white'
                                                            : 'bg-white border border-[#E4E7EC] text-slate-600 hover:bg-slate-100'
                                                    }`}
                                                >
                                                    <span>
                                                        {src.shortLabel} ({srcCnt})
                                                    </span>
                                                    {isModUnbalanced && (
                                                        <span
                                                            className="h-1.5 w-1.5 rounded-full bg-amber-500"
                                                            title="Total bobot internal modul belum 100%"
                                                        />
                                                    )}
                                                </button>
                                            );
                                        })}
                                    </div>

                                    {/* Grouped Active Indicators */}
                                    <div>
                                        {groupedActiveIndicators.map((group) => {
                                            const gSrc = group.source;
                                            const gSrcWeight = weightsBySource[gSrc.key]?.pct ?? 0;
                                            const gSrcWeightStr =
                                                weightsBySource[gSrc.key]?.pctStr ?? '0';
                                            return (
                                                <div
                                                    key={gSrc.key}
                                                    className="border-b border-[#E4E7EC] last:border-b-0"
                                                >
                                                    {/* Module Group Header Strip */}
                                                    <div className="px-5 py-2.5 bg-slate-50/90 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
                                                        <div className="flex items-center gap-2 min-w-0">
                                                            <span
                                                                className={`h-2.5 w-2.5 rounded-full shrink-0 ${gSrc.barColorClass}`}
                                                            />
                                                            <span className="text-xs font-semibold text-slate-900">
                                                                {gSrc.shortLabel}
                                                            </span>
                                                            <span className="text-[11px] text-slate-500">
                                                                · Porsi Nilai Akhir:{' '}
                                                                <strong className="text-slate-800">
                                                                    {gSrcWeight > 0
                                                                        ? `${gSrcWeightStr}%`
                                                                        : '0% (Tidak Dinilai)'}
                                                                </strong>
                                                            </span>
                                                        </div>
                                                        <div className="flex items-center gap-2 shrink-0 text-[11px]">
                                                            <span className="text-slate-500 tabular-nums">
                                                                {group.items.length} indikator
                                                            </span>
                                                            <span
                                                                className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 font-semibold tabular-nums ${
                                                                    group.isBalanced
                                                                        ? 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/20'
                                                                        : 'bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-600/25'
                                                                }`}
                                                            >
                                                                Total Modul:{' '}
                                                                {formatPct(group.weightSum)}%{' '}
                                                                {group.isBalanced ? '✓' : '≠ 100%'}
                                                            </span>
                                                        </div>
                                                    </div>

                                                    <div className="divide-y divide-slate-100">
                                                        {group.items.map((ind) => {
                                                            const indW =
                                                                Number.parseFloat(ind.weight_pct) ||
                                                                0;
                                                            const effectivePct =
                                                                (gSrcWeight * indW) / 100;
                                                            const isExpanded = Boolean(
                                                                expandedFormulaIds[ind.id],
                                                            );
                                                            const srcMeta =
                                                                SOURCE_META_MAP[ind.source_module];

                                                            return (
                                                                <div
                                                                    key={ind.id}
                                                                    className="px-5 py-4 hover:bg-slate-50/60 transition-colors"
                                                                >
                                                                    <div className="flex flex-col md:flex-row md:items-start justify-between gap-4">
                                                                        {/* Left: Human Name, Explanation & Plain Data Source */}
                                                                        <div className="min-w-0 flex-1 space-y-1">
                                                                            <div className="flex items-center gap-2 flex-wrap">
                                                                                <span
                                                                                    className={`inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ring-inset ${
                                                                                        srcMeta?.badgeClasses ??
                                                                                        'bg-slate-100 text-slate-700 ring-slate-300'
                                                                                    }`}
                                                                                >
                                                                                    {srcMeta?.shortLabel ??
                                                                                        ind.source_label}
                                                                                </span>
                                                                                <span className="text-sm font-semibold text-slate-900">
                                                                                    {ind.name}
                                                                                </span>
                                                                                <span className="font-mono text-[10px] text-slate-400">
                                                                                    {ind.code}
                                                                                </span>
                                                                                {ind.applicable_position_name && (
                                                                                    <span className="text-[10px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-600">
                                                                                        Jabatan:{' '}
                                                                                        {
                                                                                            ind.applicable_position_name
                                                                                        }
                                                                                    </span>
                                                                                )}
                                                                            </div>

                                                                            {ind.description && (
                                                                                <p className="text-xs text-slate-600 leading-relaxed">
                                                                                    {
                                                                                        ind.description
                                                                                    }
                                                                                </p>
                                                                            )}

                                                                            <div className="pt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-slate-500">
                                                                                <span className="inline-flex items-center gap-1">
                                                                                    <Database
                                                                                        className="w-3 h-3 text-slate-400 shrink-0"
                                                                                        aria-hidden="true"
                                                                                    />
                                                                                    <span>
                                                                                        Data:{' '}
                                                                                        <strong className="font-medium text-slate-700">
                                                                                            {humanizeDataSource(
                                                                                                ind.data_source,
                                                                                            )}
                                                                                        </strong>
                                                                                    </span>
                                                                                </span>
                                                                                {ind.formula_expression && (
                                                                                    <>
                                                                                        <span className="inline-flex items-center gap-1">
                                                                                            <Calculator
                                                                                                className="w-3 h-3 text-slate-400 shrink-0"
                                                                                                aria-hidden="true"
                                                                                            />
                                                                                            <span>
                                                                                                Metode:{' '}
                                                                                                <strong className="font-medium text-slate-700">
                                                                                                    {ind.formula_type_label ??
                                                                                                        ind.formula_type}
                                                                                                </strong>
                                                                                            </span>
                                                                                        </span>
                                                                                        <button
                                                                                            type="button"
                                                                                            onClick={() =>
                                                                                                setExpandedFormulaIds(
                                                                                                    (
                                                                                                        prev,
                                                                                                    ) => ({
                                                                                                        ...prev,
                                                                                                        [ind.id]:
                                                                                                            !prev[
                                                                                                                ind
                                                                                                                    .id
                                                                                                            ],
                                                                                                    }),
                                                                                                )
                                                                                            }
                                                                                            className="text-[#1E4D8C] hover:underline font-medium cursor-pointer"
                                                                                        >
                                                                                            {isExpanded
                                                                                                ? 'Sembunyikan rumus'
                                                                                                : 'Lihat rumus teknis'}
                                                                                        </button>
                                                                                    </>
                                                                                )}
                                                                            </div>

                                                                            {isExpanded &&
                                                                                ind.formula_expression && (
                                                                                    <div className="mt-2 rounded-lg bg-slate-900 text-emerald-300 px-3 py-2 text-[11px] font-mono overflow-x-auto">
                                                                                        <span className="text-slate-400 select-none">
                                                                                            v
                                                                                            {ind.formula_version ??
                                                                                                ind.version}{' '}
                                                                                            ·{' '}
                                                                                        </span>
                                                                                        {
                                                                                            ind.formula_expression
                                                                                        }
                                                                                    </div>
                                                                                )}
                                                                        </div>

                                                                        {/* Right: Weight, Effective Contribution & Actions */}
                                                                        <div className="flex items-center md:flex-col md:items-end justify-between gap-2 shrink-0">
                                                                            <div className="text-left md:text-right">
                                                                                <p className="text-sm font-bold font-mono text-slate-900 tabular-nums">
                                                                                    {formatPct(
                                                                                        indW,
                                                                                    )}
                                                                                    %{' '}
                                                                                    <span className="text-[11px] font-sans font-normal text-slate-500">
                                                                                        di{' '}
                                                                                        {srcMeta?.shortLabel ??
                                                                                            ind.source_label}
                                                                                    </span>
                                                                                </p>
                                                                                {gSrcWeight > 0 ? (
                                                                                    <p className="text-[11px] text-emerald-700 font-medium tabular-nums">
                                                                                        ≈{' '}
                                                                                        {formatPct(
                                                                                            effectivePct,
                                                                                        )}
                                                                                        % dari Nilai
                                                                                        Akhir
                                                                                    </p>
                                                                                ) : (
                                                                                    <p className="text-[11px] text-slate-400">
                                                                                        Tidak
                                                                                        dihitung
                                                                                        (sumber 0%)
                                                                                    </p>
                                                                                )}
                                                                            </div>

                                                                            <div className="inline-flex items-center gap-1.5">
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() =>
                                                                                        openFormulaHistoryDrawer(
                                                                                            ind.id,
                                                                                        )
                                                                                    }
                                                                                    className="inline-flex items-center gap-1 rounded-md border border-[#E4E7EC] bg-white px-2 py-1 text-[11px] font-medium text-slate-600 hover:bg-slate-100 cursor-pointer"
                                                                                    title="Lihat Riwayat Versi Rumus"
                                                                                >
                                                                                    <History
                                                                                        className="w-3 h-3"
                                                                                        aria-hidden="true"
                                                                                    />
                                                                                    <span>
                                                                                        v
                                                                                        {Math.max(
                                                                                            1,
                                                                                            ind.formulas_count,
                                                                                        )}
                                                                                    </span>
                                                                                </button>
                                                                                {canManage && (
                                                                                    <>
                                                                                        <button
                                                                                            type="button"
                                                                                            onClick={() =>
                                                                                                openFormulaModal(
                                                                                                    ind,
                                                                                                )
                                                                                            }
                                                                                            className="inline-flex items-center gap-1 rounded-md border border-[#C7DCF5] bg-[#EEF4FC] px-2.5 py-1 text-[11px] font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                                                                                            title="Atur Cara Penilaian Indikator Ini"
                                                                                        >
                                                                                            <SlidersHorizontal
                                                                                                className="w-3 h-3"
                                                                                                aria-hidden="true"
                                                                                            />
                                                                                            <span>
                                                                                                Atur
                                                                                                Aturan
                                                                                            </span>
                                                                                        </button>
                                                                                        <button
                                                                                            type="button"
                                                                                            onClick={() =>
                                                                                                openIndicatorModal(
                                                                                                    ind,
                                                                                                )
                                                                                            }
                                                                                            className="inline-flex items-center rounded-md border border-[#E4E7EC] bg-white p-1 text-slate-600 hover:bg-slate-100 cursor-pointer"
                                                                                            title="Edit Nama, Bobot & Status Indikator"
                                                                                            aria-label={`Edit indikator ${ind.name}`}
                                                                                        >
                                                                                            <Pencil
                                                                                                className="w-3.5 h-3.5"
                                                                                                aria-hidden="true"
                                                                                            />
                                                                                        </button>
                                                                                    </>
                                                                                )}
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            );
                                                        })}
                                                    </div>
                                                </div>
                                            );
                                        })}

                                        {groupedActiveIndicators.length === 0 && (
                                            <div className="px-5 py-10 text-center text-sm text-slate-500">
                                                {sourceFilter !== '' &&
                                                (weightsBySource[sourceFilter as SourceKey]?.pct ??
                                                    0) > 0
                                                    ? 'Belum ada indikator khusus pada modul ini — sistem menggunakan standar penilaian bawaan atau Anda dapat menambahkan indikator.'
                                                    : 'Belum ada indikator aktif untuk filter sumber ini.'}
                                            </div>
                                        )}
                                    </div>

                                    {/* Optional Non-Destructive Archived Indicators Section */}
                                    {showArchived && filteredArchivedIndicators.length > 0 && (
                                        <div className="border-t-2 border-[#E4E7EC] bg-slate-50/80">
                                            <div className="px-5 py-3 border-b border-[#E4E7EC] flex items-center gap-2">
                                                <Archive
                                                    className="w-4 h-4 text-slate-500 shrink-0"
                                                    aria-hidden="true"
                                                />
                                                <div>
                                                    <p className="text-xs font-semibold text-slate-700">
                                                        Arsip Indikator Nonaktif (
                                                        {filteredArchivedIndicators.length})
                                                    </p>
                                                    <p className="text-[11px] text-slate-500">
                                                        Tidak digunakan pada penilaian baru —
                                                        disimpan non-destruktif untuk audit trail
                                                        &amp; riwayat formula lama.
                                                    </p>
                                                </div>
                                            </div>
                                            <div className="divide-y divide-slate-200/70">
                                                {filteredArchivedIndicators.map((arch) => {
                                                    const srcMeta =
                                                        SOURCE_META_MAP[arch.source_module];
                                                    return (
                                                        <div
                                                            key={arch.id}
                                                            className="px-5 py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 opacity-80"
                                                        >
                                                            <div className="min-w-0 flex-1 space-y-0.5">
                                                                <div className="flex items-center gap-2 flex-wrap">
                                                                    <span className="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold bg-slate-200 text-slate-600">
                                                                        Arsip Nonaktif
                                                                    </span>
                                                                    <span className="text-xs font-semibold text-slate-700 line-through decoration-slate-400">
                                                                        {arch.name}
                                                                    </span>
                                                                    <span className="font-mono text-[10px] text-slate-400">
                                                                        {arch.code}
                                                                    </span>
                                                                    <span className="text-[10px] text-slate-500">
                                                                        (
                                                                        {srcMeta?.shortLabel ??
                                                                            arch.source_label}{' '}
                                                                        · eks{' '}
                                                                        {formatPct(arch.weight_pct)}
                                                                        %)
                                                                    </span>
                                                                </div>
                                                                <p className="text-[11px] text-slate-500">
                                                                    Data lama:{' '}
                                                                    {humanizeDataSource(
                                                                        arch.data_source,
                                                                    )}
                                                                </p>
                                                            </div>
                                                            <div className="inline-flex items-center gap-1.5 shrink-0">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        openFormulaHistoryDrawer(
                                                                            arch.id,
                                                                        )
                                                                    }
                                                                    className="inline-flex items-center gap-1 rounded-md border border-[#E4E7EC] bg-white px-2 py-1 text-[11px] font-medium text-slate-600 hover:bg-slate-100 cursor-pointer"
                                                                    title="Lihat Riwayat Versi Rumus Lama"
                                                                >
                                                                    <History
                                                                        className="w-3 h-3"
                                                                        aria-hidden="true"
                                                                    />
                                                                    <span>
                                                                        Riwayat v
                                                                        {Math.max(
                                                                            1,
                                                                            arch.formulas_count,
                                                                        )}
                                                                    </span>
                                                                </button>
                                                                {canManage && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            openIndicatorModal(arch)
                                                                        }
                                                                        className="inline-flex items-center rounded-md border border-[#E4E7EC] bg-white p-1 text-slate-500 hover:bg-slate-100 cursor-pointer"
                                                                        title="Edit / Aktifkan Kembali Indikator"
                                                                        aria-label={`Aktifkan atau edit ${arch.name}`}
                                                                    >
                                                                        <Pencil
                                                                            className="w-3.5 h-3.5"
                                                                            aria-hidden="true"
                                                                        />
                                                                    </button>
                                                                )}
                                                            </div>
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </>
                        ) : (
                            <div className="rounded-xl border border-[#E4E7EC] bg-white p-10 text-center text-xs text-slate-500">
                                Pilih profil KPI dari daftar departemen di sebelah kiri.
                            </div>
                        )}
                    </div>
                </div>
            </main>

            {/* MODAL 1: Create / Edit KPI Profile */}
            <Modal
                open={profileModal !== null}
                onClose={() => setProfileModal(null)}
                preventClose={profBusy}
                size="lg"
                title={
                    profileModal === 'new'
                        ? 'Buat Profil KPI Baru'
                        : 'Ubah Profil KPI Departemen'
                }
                subtitle="Kelompokkan aturan penilaian berdasarkan departemen atau jabatan tertentu."
            >
                {profileModal && (
                    <form onSubmit={handleSaveProfile} className="space-y-4">
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                            <div>
                                <label className="block mb-1">Kode Profil *</label>
                                <input
                                    type="text"
                                    required
                                    value={profForm.code}
                                    onChange={(e) =>
                                        setProfForm({ ...profForm, code: e.target.value })
                                    }
                                    placeholder="Contoh: KPI-SECURITY"
                                    className="w-full border px-3 py-1.5 font-mono uppercase"
                                />
                            </div>
                            <div className="sm:col-span-2">
                                <label className="block mb-1">Nama Profil Departemen *</label>
                                <input
                                    type="text"
                                    required
                                    value={profForm.name}
                                    onChange={(e) =>
                                        setProfForm({ ...profForm, name: e.target.value })
                                    }
                                    placeholder="Contoh: Security"
                                    className="w-full border px-3 py-1.5"
                                />
                            </div>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div>
                                <label className="block mb-1">Departemen Terkait</label>
                                <select
                                    value={profForm.department_id}
                                    onChange={(e) =>
                                        setProfForm({
                                            ...profForm,
                                            department_id: e.target.value,
                                            position_id: '',
                                        })
                                    }
                                    className="w-full border px-3 py-1.5"
                                >
                                    <option value="">-- Global / Beberapa Lini --</option>
                                    {departments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block mb-1">Khusus Jabatan (Opsional)</label>
                                <select
                                    value={profForm.position_id}
                                    disabled={profForm.department_id === ''}
                                    onChange={(e) =>
                                        setProfForm({ ...profForm, position_id: e.target.value })
                                    }
                                    className="w-full border px-3 py-1.5"
                                >
                                    <option value="">-- Berlaku untuk Semua Jabatan --</option>
                                    {filteredProfPositions.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div>
                                <label className="block mb-1">Kelompok Pekerjaan *</label>
                                <input
                                    type="text"
                                    required
                                    value={profForm.job_family}
                                    onChange={(e) =>
                                        setProfForm({ ...profForm, job_family: e.target.value })
                                    }
                                    placeholder="Contoh: sewing, security, office"
                                    className="w-full border px-3 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block mb-1">Mulai Berlaku Tanggal *</label>
                                <input
                                    type="date"
                                    required
                                    value={profForm.effective_date}
                                    onChange={(e) =>
                                        setProfForm({
                                            ...profForm,
                                            effective_date: e.target.value,
                                        })
                                    }
                                    className="w-full border px-3 py-1.5"
                                />
                            </div>
                        </div>

                        <div>
                            <label className="block mb-1">
                                Penjelasan Singkat Aturan Penilaian
                            </label>
                            <textarea
                                rows={2}
                                value={profForm.description}
                                onChange={(e) =>
                                    setProfForm({ ...profForm, description: e.target.value })
                                }
                                placeholder="Jelaskan apa saja fokus penilaian departemen ini..."
                                className="w-full border px-3 py-1.5"
                            />
                        </div>

                        <label className="flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={profForm.is_active}
                                onChange={(e) =>
                                    setProfForm({ ...profForm, is_active: e.target.checked })
                                }
                            />
                            <span>Profil Aktif</span>
                        </label>

                        {profileModal !== 'new' && (
                            <div>
                                <label className="block mb-1">
                                    Alasan Perubahan (Catatan Audit) *
                                </label>
                                <input
                                    type="text"
                                    required
                                    minLength={5}
                                    value={profForm.reason}
                                    onChange={(e) =>
                                        setProfForm({ ...profForm, reason: e.target.value })
                                    }
                                    placeholder="Contoh: Penyesuaian deskripsi departemen"
                                    className="w-full border px-3 py-1.5"
                                />
                            </div>
                        )}

                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setProfileModal(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={profBusy}
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                            >
                                {profBusy ? 'Menyimpan...' : 'Simpan Profil'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* MODAL 2: Configure Source Weights (With 3 1-Click Factory Presets) */}
            <Modal
                open={showWeightModal}
                onClose={() => setShowWeightModal(false)}
                preventClose={savingWeights}
                size="lg"
                title="Atur Bobot Nilai Akhir (Total 100%)"
                subtitle="Perubahan mulai berlaku sesuai tanggal efektif; nilai bulan lalu tetap aman."
            >
                <form onSubmit={handleSaveWeights} className="space-y-4">
                    {/* 1-Click Preset Templates */}
                    <div className="rounded-lg bg-slate-50 border border-[#E4E7EC] p-3 space-y-2">
                        <p className="text-[11px] font-semibold text-slate-600">
                            Pilih Cepat Preset Standar Pabrik:
                        </p>
                        <div className="flex flex-wrap gap-1.5">
                            <button
                                type="button"
                                onClick={() => applyWeightPreset('production')}
                                className="rounded-md border border-[#CBD2DC] bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                            >
                                Produksi (20 / 25 / 20 / 15 / 10 / 10)
                            </button>
                            <button
                                type="button"
                                onClick={() => applyWeightPreset('support')}
                                className="rounded-md border border-[#CBD2DC] bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                            >
                                Penunjang (25 / 35 / 15 / 5 / 10 / 10)
                            </button>
                            <button
                                type="button"
                                onClick={() => applyWeightPreset('non_production')}
                                className="rounded-md border border-[#C7DCF5] bg-[#EEF4FC] px-2.5 py-1 text-[11px] font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                            >
                                Non-Produksi / Security / Office (30 / 40 / 10 / 0 / 10 / 10)
                            </button>
                        </div>
                    </div>

                    {/* 6 Source Rows */}
                    <div className="space-y-2">
                        {SOURCE_MODULES.map((src) => {
                            const row = weightEdits[src.key];
                            const rowWeight = Number.parseFloat(row?.weight || '0') || 0;
                            const rowRequired = row?.required ?? false;
                            return (
                                <div
                                    key={src.key}
                                    className="rounded-lg border border-[#E4E7EC] px-3.5 py-2.5 bg-white space-y-1.5"
                                >
                                    <div className="flex items-center justify-between gap-3">
                                        <div className="min-w-0">
                                            <p className="text-xs font-semibold text-slate-900">
                                                {src.shortLabel}
                                            </p>
                                            <p className="text-[11px] text-slate-500 truncate">
                                                {src.plainDescription(smvEnabled)}
                                            </p>
                                        </div>
                                        <div className="flex items-center gap-3 shrink-0">
                                            <label
                                                className={`inline-flex items-center gap-1.5 text-xs ${
                                                    rowWeight <= 0
                                                        ? 'text-slate-400 cursor-not-allowed'
                                                        : 'text-slate-600 cursor-pointer'
                                                }`}
                                            >
                                                <input
                                                    type="checkbox"
                                                    disabled={rowWeight <= 0}
                                                    checked={rowRequired}
                                                    onChange={(e) =>
                                                        setWeightEdits((prev) => ({
                                                            ...prev,
                                                            [src.key]: {
                                                                ...prev[src.key],
                                                                required: e.target.checked,
                                                            },
                                                        }))
                                                    }
                                                />
                                                <span>Wajib</span>
                                            </label>
                                            <div className="flex items-center gap-1">
                                                <input
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    max="100"
                                                    value={row?.weight ?? '0.00'}
                                                    onChange={(e) => {
                                                        const raw = e.target.value;
                                                        const num = Number.parseFloat(raw);
                                                        setWeightEdits((prev) => ({
                                                            ...prev,
                                                            [src.key]: {
                                                                weight: raw,
                                                                required:
                                                                    Number.isFinite(num) && num <= 0
                                                                        ? false
                                                                        : prev[src.key].required,
                                                            },
                                                        }));
                                                    }}
                                                    className="w-20 border px-2 py-1 text-right text-sm font-mono tabular-nums"
                                                />
                                                <span className="text-xs text-slate-500">%</span>
                                            </div>
                                        </div>
                                    </div>
                                    {rowWeight > 0 && !rowRequired && (
                                        <p className="text-[11px] text-amber-800 bg-amber-50 border border-amber-200/80 rounded px-2.5 py-1">
                                            Catatan: Sumber berbobot &gt;0% yang tidak dicentang
                                            Wajib tetap menahan skor ke PENDING jika datanya belum
                                            lengkap. Setel bobot 0% jika sumber ini tidak digunakan.
                                        </p>
                                    )}
                                </div>
                            );
                        })}
                    </div>

                    {/* Live 100% Validation Banner */}
                    <div
                        className={`flex items-center justify-between rounded-lg px-4 py-2.5 text-sm font-semibold ${
                            totalWeightCents === 10000
                                ? 'bg-emerald-50 text-emerald-800 border border-emerald-200'
                                : 'bg-red-50 text-red-800 border border-red-200'
                        }`}
                    >
                        <span>Total Bobot</span>
                        <span className="font-mono tabular-nums">
                            {(totalWeightCents / 100).toFixed(2)}%{' '}
                            {totalWeightCents === 10000 ? '✓ Pas 100%' : '(Harus tepat 100%)'}
                        </span>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block mb-1">Mulai Berlaku Tanggal *</label>
                            <input
                                type="date"
                                required
                                value={weightEffDate}
                                onChange={(e) => setWeightEffDate(e.target.value)}
                                className="w-full border px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block mb-1">Alasan Perubahan Bobot *</label>
                            <input
                                type="text"
                                required
                                minLength={5}
                                value={weightNotes}
                                onChange={(e) => setWeightNotes(e.target.value)}
                                placeholder="Contoh: Penyesuaian target 2027..."
                                className="w-full border px-3 py-1.5"
                            />
                        </div>
                    </div>

                    {openPeriods.length > 0 &&
                        openPeriods.some((p) => weightEffDate > p.end_date) && (
                            <div className="rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-[11px] text-amber-900 space-y-2">
                                <p>
                                    <strong>Perhatian Tanggal Berlaku:</strong> Tanggal{' '}
                                    <span className="font-mono font-semibold">{weightEffDate}</span>{' '}
                                    lebih baru dari tanggal akhir periode terbuka berikut sehingga{' '}
                                    <strong>tidak akan diterapkan</strong> saat rekalkulasi periode
                                    tersebut:
                                </p>
                                <div className="flex flex-wrap gap-1.5">
                                    {openPeriods
                                        .filter((p) => weightEffDate > p.end_date)
                                        .map((p) => (
                                            <button
                                                key={p.id}
                                                type="button"
                                                onClick={() => setWeightEffDate(p.start_date)}
                                                className="rounded-md border border-amber-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-amber-900 hover:bg-amber-100 cursor-pointer"
                                            >
                                                Terapkan ke {p.code} (set {p.start_date})
                                            </button>
                                        ))}
                                </div>
                            </div>
                        )}

                    {canRunScoring && (
                        <label className="flex items-start gap-2.5 rounded-lg border border-[#C7DCF5] bg-[#EEF4FC]/70 px-3.5 py-2.5 text-xs text-slate-800 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={weightAutoRecalc}
                                onChange={(e) => setWeightAutoRecalc(e.target.checked)}
                                className="mt-0.5 rounded border-slate-300 text-[#1E4D8C]"
                            />
                            <span>
                                <strong className="text-[#1E4D8C]">
                                    Sinkronisasi Dinamis Otomatis (Direkomendasikan):
                                </strong>{' '}
                                Langsung perbarui skor seluruh karyawan, Histori Performa, Peringkat,
                                &amp; Rekomendasi PKWTT pada semua periode terbuka setelah bobot
                                disimpan.
                            </span>
                        </label>
                    )}

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setShowWeightModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={savingWeights || totalWeightCents !== 10000}
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                        >
                            {savingWeights ? 'Menyimpan...' : 'Simpan Bobot Baru'}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 3: Create / Edit Indicator (Complete Blade Fields + Live Module 100% Preview) */}
            <Modal
                open={indicatorModal !== null}
                onClose={() => setIndicatorModal(null)}
                preventClose={indBusy}
                size="lg"
                title={
                    indicatorModal === 'new'
                        ? 'Tambah Indikator Penilaian Baru'
                        : 'Ubah Indikator Penilaian'
                }
                subtitle={
                    indicatorModal === 'new'
                        ? 'Isi nama aspek penilaian, bobot di dalam modul, dan rumus awalnya.'
                        : 'Untuk mengganti rumus hitungnya, gunakan tombol Atur Aturan agar histori lama tetap tersimpan.'
                }
            >
                {indicatorModal && (
                    <form onSubmit={handleSaveIndicator} className="space-y-4">
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                            <div>
                                <label className="block mb-1">Sumber Penilaian *</label>
                                <select
                                    disabled={indicatorModal !== 'new'}
                                    value={indForm.source_module}
                                    onChange={(e) =>
                                        setIndForm({ ...indForm, source_module: e.target.value })
                                    }
                                    className="w-full border px-3 py-1.5"
                                >
                                    {SOURCE_MODULES.map((src) => (
                                        <option key={src.key} value={src.key}>
                                            {src.shortLabel}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block mb-1">Kode Singkat *</label>
                                <input
                                    type="text"
                                    required
                                    disabled={indicatorModal !== 'new'}
                                    value={indForm.code}
                                    onChange={(e) =>
                                        setIndForm({ ...indForm, code: e.target.value })
                                    }
                                    placeholder="Contoh: SEC-PTR"
                                    className="w-full border px-3 py-1.5 font-mono uppercase"
                                />
                            </div>
                            <div>
                                <label className="block mb-1">Bobot di Modul (%) *</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    max="100"
                                    required
                                    value={indForm.weight_pct}
                                    onChange={(e) =>
                                        setIndForm({ ...indForm, weight_pct: e.target.value })
                                    }
                                    className="w-full border px-3 py-1.5 font-mono"
                                />
                            </div>
                        </div>

                        {indicatorModulePreview && (
                            <div
                                className={`flex flex-wrap items-center justify-between gap-2 rounded-lg px-3.5 py-2 text-xs ${
                                    indicatorModulePreview.isExact100
                                        ? 'bg-emerald-50 text-emerald-800 border border-emerald-200'
                                        : 'bg-amber-50 text-amber-900 border border-amber-200'
                                }`}
                            >
                                <span>
                                    Total bobot aktif di modul ini setelah disimpan (indikator lain:{' '}
                                    {formatPct(indicatorModulePreview.otherSum)}%):
                                </span>
                                <span className="font-mono font-semibold tabular-nums">
                                    {formatPct(indicatorModulePreview.projectedSum)}%{' '}
                                    {indicatorModulePreview.isExact100
                                        ? '✓ Pas 100%'
                                        : '(Idealnya tepat 100%)'}
                                </span>
                            </div>
                        )}

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div>
                                <label className="block mb-1">Nama Aspek Penilaian *</label>
                                <input
                                    type="text"
                                    required
                                    value={indForm.name}
                                    onChange={(e) =>
                                        setIndForm({ ...indForm, name: e.target.value })
                                    }
                                    placeholder="Contoh: Realisasi Patroli Pos"
                                    className="w-full border px-3 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block mb-1">Sumber Data Acuan *</label>
                                <input
                                    type="text"
                                    required
                                    value={indForm.data_source}
                                    onChange={(e) =>
                                        setIndForm({ ...indForm, data_source: e.target.value })
                                    }
                                    placeholder="Contoh: Log Patroli & Buku Mutasi"
                                    className="w-full border px-3 py-1.5"
                                />
                            </div>
                        </div>

                        <div>
                            <label className="block mb-1">
                                Penjelasan Sederhana (Ditampilkan ke User)
                            </label>
                            <textarea
                                rows={2}
                                value={indForm.description}
                                onChange={(e) =>
                                    setIndForm({ ...indForm, description: e.target.value })
                                }
                                placeholder="Jelaskan apa yang dinilai dari aspek ini..."
                                className="w-full border px-3 py-1.5"
                            />
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                            <div>
                                <label className="block mb-1">Nilai Minimum *</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    required
                                    value={indForm.min_score}
                                    onChange={(e) =>
                                        setIndForm({ ...indForm, min_score: e.target.value })
                                    }
                                    className="w-full border px-3 py-1.5 font-mono"
                                />
                            </div>
                            <div>
                                <label className="block mb-1">Nilai Maksimum *</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    required
                                    value={indForm.max_score}
                                    onChange={(e) =>
                                        setIndForm({ ...indForm, max_score: e.target.value })
                                    }
                                    className="w-full border px-3 py-1.5 font-mono"
                                />
                            </div>
                            <div>
                                <label className="block mb-1">Khusus Jabatan</label>
                                <select
                                    value={indForm.applicable_position_id}
                                    onChange={(e) =>
                                        setIndForm({
                                            ...indForm,
                                            applicable_position_id: e.target.value,
                                        })
                                    }
                                    className="w-full border px-3 py-1.5"
                                >
                                    <option value="">Semua Jabatan di Departemen</option>
                                    {profilePositions.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        {indicatorModal === 'new' ? (
                            <div className="pt-3 border-t border-slate-100 space-y-3">
                                <div>
                                    <h4 className="text-xs font-semibold text-slate-800">
                                        Cara Perhitungan Nilai Awal
                                    </h4>
                                    <p className="text-[11px] text-slate-500">
                                        Cukup pilih metode penilaian — rumus teknis akan dibuat
                                        otomatis oleh sistem.
                                    </p>
                                </div>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                    <div>
                                        <label className="block mb-1">Metode Penilaian *</label>
                                        <select
                                            value={indForm.formula_type}
                                            onChange={(e) => {
                                                const ft = e.target.value;
                                                const tpl = defaultFormulaTemplateForType(ft);
                                                setIndForm({
                                                    ...indForm,
                                                    formula_type: ft,
                                                    formula_expression: tpl.expression,
                                                    parameters_json: tpl.paramsJson,
                                                });
                                            }}
                                            className="w-full border px-3 py-1.5"
                                        >
                                            {FORMULA_TYPES.map((ft) => (
                                                <option key={ft.key} value={ft.key}>
                                                    {ft.label}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="block mb-1">Mulai Berlaku *</label>
                                        <input
                                            type="date"
                                            required
                                            value={indForm.effective_date}
                                            onChange={(e) =>
                                                setIndForm({
                                                    ...indForm,
                                                    effective_date: e.target.value,
                                                })
                                            }
                                            className="w-full border px-3 py-1.5"
                                        />
                                    </div>
                                </div>

                                <button
                                    type="button"
                                    onClick={() => setShowAdvancedIndFormula((v) => !v)}
                                    className="inline-flex items-center gap-1.5 text-[11px] font-medium text-slate-500 hover:text-slate-800 cursor-pointer"
                                >
                                    <Code2 className="w-3.5 h-3.5" aria-hidden="true" />
                                    <span>
                                        {showAdvancedIndFormula
                                            ? 'Sembunyikan pengaturan teknis'
                                            : 'Pengaturan teknis rumus & JSON (Opsional — khusus Admin IT)'}
                                    </span>
                                </button>

                                {showAdvancedIndFormula && (
                                    <div className="rounded-lg border border-[#E4E7EC] bg-slate-50 p-3 space-y-3">
                                        <div>
                                            <label className="block mb-1">
                                                Rumus Perhitungan Teknis *
                                            </label>
                                            <input
                                                type="text"
                                                required
                                                value={indForm.formula_expression}
                                                onChange={(e) =>
                                                    setIndForm({
                                                        ...indForm,
                                                        formula_expression: e.target.value,
                                                    })
                                                }
                                                placeholder="(realisasi / target) * 100"
                                                className="w-full border px-3 py-1.5 text-xs font-mono"
                                            />
                                        </div>
                                        <div>
                                            <label className="block mb-1">
                                                Parameter Tambahan (JSON)
                                            </label>
                                            <textarea
                                                rows={2}
                                                value={indForm.parameters_json}
                                                onChange={(e) =>
                                                    setIndForm({
                                                        ...indForm,
                                                        parameters_json: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 text-xs font-mono"
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <>
                                <div className="rounded-lg border border-[#E4E7EC] bg-slate-50/70 px-3.5 py-2.5">
                                    <label className="inline-flex items-start gap-2.5 text-xs text-slate-800 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={indForm.is_active}
                                            onChange={(e) =>
                                                setIndForm({
                                                    ...indForm,
                                                    is_active: e.target.checked,
                                                })
                                            }
                                            className="mt-0.5"
                                        />
                                        <span>
                                            <strong className="font-semibold">
                                                Indikator Aktif (masuk perhitungan skor)
                                            </strong>
                                            <span className="block text-[11px] text-slate-500 mt-0.5">
                                                Hilangkan centang untuk mengarsipkan indikator
                                                secara aman tanpa menghapus histori penilaian lama.
                                            </span>
                                        </span>
                                    </label>
                                </div>
                                <div>
                                    <label className="block mb-1">
                                        Alasan Perubahan (Catatan Audit) *
                                    </label>
                                    <input
                                        type="text"
                                        required
                                        minLength={5}
                                        value={indForm.reason}
                                        onChange={(e) =>
                                            setIndForm({ ...indForm, reason: e.target.value })
                                        }
                                        placeholder="Contoh: Penyesuaian bobot internal modul agar tepat 100%"
                                        className="w-full border px-3 py-1.5"
                                    />
                                </div>
                            </>
                        )}

                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setIndicatorModal(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={indBusy}
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                            >
                                {indBusy ? 'Menyimpan...' : 'Simpan Indikator'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            {/* MODAL 4: Visual No-Code Rule Builder ("Atur Cara Penilaian") */}
            <Modal
                open={formulaTarget !== null}
                onClose={() => setFormulaTarget(null)}
                preventClose={formulaBusy}
                size="lg"
                title="Atur Cara Penilaian"
                subtitle={
                    formulaTarget
                        ? `${formulaTarget.name} (${formulaTarget.code} · Versi ${formulaTarget.formula_version ?? formulaTarget.version})`
                        : undefined
                }
            >
                {formulaTarget && (
                    <form onSubmit={handlePublishFormula} className="space-y-4">
                        {formulaTarget.description && (
                            <div className="rounded-lg bg-slate-50 border border-[#E4E7EC] px-3.5 py-2.5 text-xs text-slate-700">
                                <span className="font-semibold text-slate-900">Yang Dinilai:</span>{' '}
                                {formulaTarget.description}
                            </div>
                        )}

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div>
                                <label className="block mb-1">Metode Penilaian *</label>
                                <select
                                    value={formulaForm.formula_type}
                                    onChange={(e) => handleFormulaTypeChange(e.target.value)}
                                    className="w-full border px-3 py-1.5"
                                >
                                    {FORMULA_TYPES.map((ft) => (
                                        <option key={ft.key} value={ft.key}>
                                            {ft.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block mb-1">Mulai Berlaku Tanggal *</label>
                                <input
                                    type="date"
                                    required
                                    value={formulaForm.effective_date}
                                    onChange={(e) =>
                                        setFormulaForm({
                                            ...formulaForm,
                                            effective_date: e.target.value,
                                        })
                                    }
                                    className="w-full border px-3 py-1.5"
                                />
                            </div>
                        </div>

                        {/* Contextual Visual No-Code Rule Controls */}
                        <div className="rounded-xl border border-[#E4E7EC] bg-slate-50/70 p-4 space-y-3">
                            <p className="text-xs font-semibold text-slate-800">
                                Pengaturan Standar Nilai
                            </p>

                            {formulaForm.formula_type === 'defect_rate' ? (
                                <div className="space-y-2.5">
                                    <div>
                                        <label className="block mb-1">
                                            Potongan Poin per 1% Cacat / Rework Aktual
                                        </label>
                                        <div className="flex items-center gap-2">
                                            <input
                                                type="number"
                                                min={1}
                                                max={50}
                                                value={visualRules.penalty_multiplier}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        penalty_multiplier: e.target.value,
                                                    })
                                                }
                                                className="w-24 border px-3 py-1.5 font-mono"
                                            />
                                            <span className="text-xs text-slate-500">
                                                poin / 1% cacat aktual
                                            </span>
                                        </div>
                                    </div>
                                    <p className="text-[11px] text-slate-600 bg-white border border-[#E4E7EC] rounded-lg px-3 py-2">
                                        Prinsip Evidence-Based: dihitung dari total defect / rework
                                        aktual hasil inspeksi QC atau produksi tanpa atribusi
                                        dugaan penyebab.
                                    </p>
                                </div>
                            ) : formulaForm.formula_type === 'threshold' ? (
                                formulaCodeUpper === 'HRD-DSP' ? (
                                    <div className="grid grid-cols-3 gap-3">
                                        <div>
                                            <label className="block mb-1">Potongan SP 1</label>
                                            <input
                                                type="number"
                                                min={0}
                                                max={100}
                                                value={visualRules.sp1_penalty}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        sp1_penalty: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 font-mono"
                                            />
                                        </div>
                                        <div>
                                            <label className="block mb-1">Potongan SP 2</label>
                                            <input
                                                type="number"
                                                min={0}
                                                max={100}
                                                value={visualRules.sp2_penalty}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        sp2_penalty: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 font-mono"
                                            />
                                        </div>
                                        <div>
                                            <label className="block mb-1">Potongan SP 3</label>
                                            <input
                                                type="number"
                                                min={0}
                                                max={100}
                                                value={visualRules.sp3_penalty}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        sp3_penalty: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 font-mono"
                                            />
                                        </div>
                                    </div>
                                ) : formulaCodeUpper === 'HSE-VIO' ? (
                                    <div className="grid grid-cols-3 gap-3">
                                        <div>
                                            <label className="block mb-1">Pelanggaran Ringan</label>
                                            <input
                                                type="number"
                                                min={0}
                                                max={100}
                                                value={visualRules.minor_penalty}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        minor_penalty: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 font-mono"
                                            />
                                        </div>
                                        <div>
                                            <label className="block mb-1">Pelanggaran Sedang</label>
                                            <input
                                                type="number"
                                                min={0}
                                                max={100}
                                                value={visualRules.major_penalty}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        major_penalty: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 font-mono"
                                            />
                                        </div>
                                        <div>
                                            <label className="block mb-1">Pelanggaran Kritis</label>
                                            <input
                                                type="number"
                                                min={0}
                                                max={100}
                                                value={visualRules.critical_penalty}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        critical_penalty: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 font-mono"
                                            />
                                        </div>
                                    </div>
                                ) : formulaCodeUpper.includes('MTTR') ||
                                  formulaCodeUpper.includes('RSP') ? (
                                    <div>
                                        <label className="block mb-1">
                                            Target Batas Waktu Penanganan (SLA)
                                        </label>
                                        <div className="flex items-center gap-2">
                                            <input
                                                type="number"
                                                min={5}
                                                max={240}
                                                value={visualRules.sla_minutes}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        sla_minutes: e.target.value,
                                                    })
                                                }
                                                className="w-28 border px-3 py-1.5 font-mono"
                                            />
                                            <span className="text-xs text-slate-500">
                                                menit (selesai ≤ batas ini = nilai 100)
                                            </span>
                                        </div>
                                    </div>
                                ) : (
                                    <div>
                                        <label className="block mb-1">
                                            Potongan Poin per Kasus / Insiden
                                        </label>
                                        <div className="flex items-center gap-2">
                                            <input
                                                type="number"
                                                min={1}
                                                max={100}
                                                value={visualRules.penalty_per_case}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        penalty_per_case: e.target.value,
                                                    })
                                                }
                                                className="w-28 border px-3 py-1.5 font-mono"
                                            />
                                            <span className="text-xs text-slate-500">
                                                poin dipotong per insiden terverifikasi
                                            </span>
                                        </div>
                                    </div>
                                )
                            ) : formulaForm.formula_type === 'productivity' ? (
                                <div className="space-y-2.5">
                                    <div>
                                        <label className="block mb-1">Batas Nilai Maksimal</label>
                                        <div className="flex items-center gap-2">
                                            <input
                                                type="number"
                                                min={100}
                                                max={120}
                                                value={visualRules.cap_max}
                                                onChange={(e) =>
                                                    updateVisualRule({ cap_max: e.target.value })
                                                }
                                                className="w-28 border px-3 py-1.5 font-mono"
                                            />
                                            <span className="text-xs text-slate-500">poin</span>
                                        </div>
                                    </div>
                                    <p className="text-[11px] text-slate-600 bg-white border border-[#E4E7EC] rounded-lg px-3 py-2">
                                        {smvEnabled ? (
                                            <>
                                                Prinsip Evidence-Based: dihitung langsung dari{' '}
                                                <strong>Earned SMV ÷ Jam Kerja Aktual</strong> tanpa
                                                pencatatan downtime manual.
                                            </>
                                        ) : (
                                            <>
                                                Prinsip Evidence-Based (Mode Per-Line Non-SMV):
                                                membandingkan{' '}
                                                <strong>
                                                    Output per Orang-Jam Aktual Line
                                                </strong>{' '}
                                                terhadap standar target Line pada hari hadir
                                                operator.
                                            </>
                                        )}
                                    </p>
                                </div>
                            ) : formulaCodeUpper === 'PROD-CST' ? (
                                <div>
                                    <label className="block mb-1">
                                        Ambang Pencapaian Target Harian Line (%)
                                    </label>
                                    <div className="flex items-center gap-2">
                                        <input
                                            type="number"
                                            min={50}
                                            max={100}
                                            value={visualRules.consistency_threshold}
                                            onChange={(e) =>
                                                updateVisualRule({
                                                    consistency_threshold: e.target.value,
                                                })
                                            }
                                            className="w-24 border px-3 py-1.5 font-mono"
                                        />
                                        <span className="text-xs text-slate-500">
                                            % (hari dengan pencapaian ≥ ambang ini dihitung
                                            konsisten)
                                        </span>
                                    </div>
                                </div>
                            ) : formulaForm.formula_type === 'skill_based' ? (
                                <div className="flex flex-wrap gap-2">
                                    {[
                                        'L0 = 0',
                                        'L1 = 25',
                                        'L2 = 50',
                                        'L3 = 75',
                                        'L4 = 100',
                                    ].map((lvl) => (
                                        <span
                                            key={lvl}
                                            className="rounded-lg bg-white border border-[#E4E7EC] px-2.5 py-1 text-xs font-semibold text-slate-800 font-mono"
                                        >
                                            {lvl}
                                        </span>
                                    ))}
                                </div>
                            ) : formulaCodeUpper === 'HRD-TRN' ? (
                                <div className="space-y-2.5">
                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                        <div>
                                            <label className="block mb-1">
                                                Sertifikasi / Post-Test (Tinggi)
                                            </label>
                                            <input
                                                type="number"
                                                min={1}
                                                max={100}
                                                value={visualRules.training_cert_score}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        training_cert_score: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 font-mono"
                                            />
                                            <p className="mt-0.5 text-[10px] text-slate-500">
                                                Bobot 3× · memakai nilai post-test bila diisi
                                            </p>
                                        </div>
                                        <div>
                                            <label className="block mb-1">
                                                Training / Drill Wajib (Sedang)
                                            </label>
                                            <input
                                                type="number"
                                                min={1}
                                                max={100}
                                                value={visualRules.training_mandatory_score}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        training_mandatory_score: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 font-mono"
                                            />
                                            <p className="mt-0.5 text-[10px] text-slate-500">
                                                Bobot 2× · drill K3 / APAR / SOP wajib
                                            </p>
                                        </div>
                                        <div>
                                            <label className="block mb-1">
                                                Training Rutin (Kecil)
                                            </label>
                                            <input
                                                type="number"
                                                min={1}
                                                max={100}
                                                value={visualRules.training_routine_score}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        training_routine_score: e.target.value,
                                                    })
                                                }
                                                className="w-full border px-3 py-1.5 font-mono"
                                            />
                                            <p className="mt-0.5 text-[10px] text-slate-500">
                                                Bobot 1× · briefing / training rutin internal
                                            </p>
                                        </div>
                                    </div>
                                    <p className="text-[11px] text-slate-600 bg-white border border-[#E4E7EC] rounded-lg px-3 py-2">
                                        Skor mengikuti tingkat tertinggi yang lulus dikalikan rasio
                                        penyelesaian berbobot (Sertifikasi 3×, Wajib/Drill 2×, Rutin
                                        1×). Jika belum ada jadwal pelatihan pada periode ini, skor
                                        otomatis 100.
                                    </p>
                                </div>
                            ) : formulaCodeUpper === 'HRD-PNC' ? (
                                <div>
                                    <label className="block mb-1">
                                        Toleransi Keterlambatan (Grace Period)
                                    </label>
                                    <div className="flex items-center gap-2">
                                        <input
                                            type="number"
                                            min={0}
                                            max={30}
                                            value={visualRules.grace_minutes}
                                            onChange={(e) =>
                                                updateVisualRule({ grace_minutes: e.target.value })
                                            }
                                            className="w-24 border px-3 py-1.5 font-mono"
                                        />
                                        <span className="text-xs text-slate-500">
                                            menit setelah jam masuk (0 = ketat tepat waktu)
                                        </span>
                                    </div>
                                </div>
                            ) : formulaCodeUpper === 'HRD-REG' ? (
                                <div>
                                    <label className="block mb-1">
                                        Potongan Poin per Pelanggaran PP
                                    </label>
                                    <div className="flex items-center gap-2">
                                        <input
                                            type="number"
                                            min={1}
                                            max={50}
                                            value={visualRules.penalty_per_case}
                                            onChange={(e) =>
                                                updateVisualRule({
                                                    penalty_per_case: e.target.value,
                                                })
                                            }
                                            className="w-24 border px-3 py-1.5 font-mono"
                                        />
                                        <span className="text-xs text-slate-500">
                                            poin per pelanggaran terverifikasi
                                        </span>
                                    </div>
                                </div>
                            ) : (
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div>
                                        <label className="block mb-1">Batas Nilai Maksimal</label>
                                        <div className="flex items-center gap-1.5">
                                            <input
                                                type="number"
                                                min={100}
                                                max={120}
                                                value={visualRules.cap_max}
                                                onChange={(e) =>
                                                    updateVisualRule({ cap_max: e.target.value })
                                                }
                                                className="w-24 border px-3 py-1.5 font-mono"
                                            />
                                            <span className="text-xs text-slate-500">poin</span>
                                        </div>
                                    </div>
                                    <div>
                                        <label className="block mb-1">
                                            Target Minimal Lulus (Opsional)
                                        </label>
                                        <div className="flex items-center gap-1.5">
                                            <input
                                                type="number"
                                                min={0}
                                                max={100}
                                                value={visualRules.target_min}
                                                onChange={(e) =>
                                                    updateVisualRule({
                                                        target_min: e.target.value,
                                                    })
                                                }
                                                placeholder="Misal: 90"
                                                className="w-28 border px-3 py-1.5 font-mono"
                                            />
                                            <span className="text-xs text-slate-500">%</span>
                                        </div>
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* Live Plain-Indonesian Calculation Simulation */}
                        {formulaPreviewLines.length > 0 && (
                            <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5 space-y-1.5">
                                <p className="text-xs font-semibold text-emerald-900 flex items-center gap-1.5">
                                    <Sparkles
                                        className="w-3.5 h-3.5 text-emerald-700"
                                        aria-hidden="true"
                                    />
                                    <span>Contoh Hasil Penilaian Otomatis</span>
                                </p>
                                <ul className="space-y-1 text-xs text-emerald-800">
                                    {formulaPreviewLines.map((line, idx) => (
                                        <li key={idx}>• {line}</li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        <div>
                            <label className="block mb-1">
                                Alasan Perubahan Aturan (Wajib untuk Audit) *
                            </label>
                            <textarea
                                rows={2}
                                required
                                minLength={5}
                                value={formulaForm.change_notes}
                                onChange={(e) =>
                                    setFormulaForm({
                                        ...formulaForm,
                                        change_notes: e.target.value,
                                    })
                                }
                                placeholder="Contoh: Penyesuaian standar penilaian mulai bulan depan..."
                                className="w-full border px-3 py-1.5"
                            />
                        </div>

                        {/* Collapsed Technical Override */}
                        <div>
                            <button
                                type="button"
                                onClick={() => setShowAdvancedFormula((v) => !v)}
                                className="inline-flex items-center gap-1.5 text-[11px] font-medium text-slate-500 hover:text-slate-800 cursor-pointer"
                            >
                                <Code2 className="w-3.5 h-3.5" aria-hidden="true" />
                                <span>
                                    {showAdvancedFormula
                                        ? 'Sembunyikan mode teknis'
                                        : 'Mode Teknis: Edit Rumus & JSON Manual (Khusus Admin IT)'}
                                </span>
                            </button>

                            {showAdvancedFormula && (
                                <div className="mt-2.5 rounded-lg border border-[#E4E7EC] bg-slate-50 p-3 space-y-3">
                                    <div>
                                        <label className="block mb-1">
                                            Ekspresi Rumus Teknis *
                                        </label>
                                        <textarea
                                            rows={2}
                                            required
                                            value={formulaForm.formula_expression}
                                            onChange={(e) =>
                                                setFormulaForm({
                                                    ...formulaForm,
                                                    formula_expression: e.target.value,
                                                })
                                            }
                                            className="w-full border px-3 py-1.5 text-xs font-mono"
                                        />
                                    </div>
                                    <div>
                                        <label className="block mb-1">Parameter JSON</label>
                                        <textarea
                                            rows={3}
                                            value={formulaForm.parameters_json}
                                            onChange={(e) =>
                                                setFormulaForm({
                                                    ...formulaForm,
                                                    parameters_json: e.target.value,
                                                })
                                            }
                                            className="w-full border px-3 py-1.5 text-xs font-mono"
                                        />
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="epms-modal-footer !justify-between">
                            <span className="text-[11px] text-slate-500">
                                Aturan lama tetap tersimpan di riwayat.
                            </span>
                            <div className="flex items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => setFormulaTarget(null)}
                                    className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={formulaBusy}
                                    className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                                >
                                    {formulaBusy ? 'Menyimpan...' : 'Simpan Aturan Baru'}
                                </button>
                            </div>
                        </div>
                    </form>
                )}
            </Modal>

            {/* DRAWER 5: Formula Version History */}
            <SlideOverDrawer
                open={Boolean(filters.historyIndicatorId)}
                onClose={closeFormulaHistoryDrawer}
                title="Riwayat Perubahan Rumus"
                subtitle={
                    historyIndicator
                        ? `${historyIndicator.name} (${historyIndicator.code})`
                        : filters.historyIndicatorId
                          ? `Indikator #${filters.historyIndicatorId}`
                          : undefined
                }
            >
                {formulaHistory.length === 0 ? (
                    <p className="text-xs text-slate-500">
                        Belum ada riwayat versi rumus tercatat untuk indikator ini.
                    </p>
                ) : (
                    formulaHistory.map((f) => {
                        const formattedParams = prettyJson(f.parameters_json);
                        return (
                            <div
                                key={f.id}
                                className={`rounded-xl border p-4 space-y-2.5 ${
                                    f.is_current
                                        ? 'border-[#C7DCF5] bg-[#EEF4FC]/45'
                                        : 'border-[#E4E7EC] bg-slate-50/60'
                                }`}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <div className="flex items-center gap-2">
                                        <span
                                            className={`font-mono text-xs font-bold px-2 py-0.5 rounded ${
                                                f.is_current
                                                    ? 'bg-[#1E4D8C] text-white'
                                                    : 'bg-slate-200 text-slate-700'
                                            }`}
                                        >
                                            v{f.version}
                                        </span>
                                        <span className="text-xs font-semibold text-slate-800">
                                            {f.formula_type_label}
                                        </span>
                                    </div>
                                    <span className="text-xs text-slate-500 tabular-nums">
                                        Efektif {formatIdDate(f.effective_date)}
                                    </span>
                                </div>
                                <code className="block text-xs font-mono bg-slate-900 text-emerald-300 rounded-lg p-3 overflow-x-auto">
                                    {f.formula_expression}
                                </code>
                                {formattedParams !== '' && (
                                    <pre className="text-[11px] font-mono bg-white border border-[#E4E7EC] rounded-lg p-2.5 text-slate-700 overflow-x-auto">
                                        {formattedParams}
                                    </pre>
                                )}
                                <p className="text-xs text-slate-600">
                                    <strong>Catatan:</strong> {f.change_notes || '-'}
                                </p>
                                <p className="text-[11px] text-slate-400">
                                    Diterbitkan oleh {f.created_by_name ?? 'Sistem'}
                                    {f.created_at ? ` · ${formatIdDate(f.created_at)}` : ''}
                                </p>
                            </div>
                        );
                    })
                )}
            </SlideOverDrawer>

            {/* DRAWER 6: Weight Version History */}
            <SlideOverDrawer
                open={showWeightHistoryDrawer && selectedProfile !== null}
                onClose={() => setShowWeightHistoryDrawer(false)}
                title="Riwayat Perubahan Bobot"
                subtitle={selectedProfile?.display_name}
            >
                {weightHistoryByVersion.length === 0 ? (
                    <p className="text-xs text-slate-500">
                        Belum ada riwayat perubahan bobot untuk profil ini.
                    </p>
                ) : (
                    weightHistoryByVersion.map(([ver, rows]) => {
                        const first = rows[0];
                        return (
                            <div
                                key={ver}
                                className={`rounded-xl border p-4 space-y-3 ${
                                    first.is_active
                                        ? 'border-[#C7DCF5] bg-[#EEF4FC]/45'
                                        : 'border-[#E4E7EC] bg-slate-50/60'
                                }`}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <div className="flex items-center gap-2">
                                        <span
                                            className={`font-mono text-xs font-bold px-2 py-0.5 rounded ${
                                                first.is_active
                                                    ? 'bg-[#1E4D8C] text-white'
                                                    : 'bg-slate-200 text-slate-700'
                                            }`}
                                        >
                                            v{ver}
                                        </span>
                                        <span className="text-xs font-medium text-slate-700">
                                            {first.is_active ? 'Aktif Saat Ini' : 'Arsip Lama'}
                                        </span>
                                    </div>
                                    <span className="text-xs text-slate-500 tabular-nums">
                                        Efektif {formatIdDate(first.effective_date)}
                                    </span>
                                </div>
                                <div className="grid grid-cols-3 gap-2">
                                    {SOURCE_MODULES.map((src) => {
                                        const r = rows.find((x) => x.source_module === src.key);
                                        if (!r) return null;
                                        return (
                                            <div
                                                key={src.key}
                                                className="rounded-md bg-white border border-[#E4E7EC] px-2.5 py-1.5 text-xs"
                                            >
                                                <span className="text-slate-500 block text-[10px] truncate">
                                                    {src.shortLabel}
                                                </span>
                                                <span className="font-mono font-semibold text-slate-900 tabular-nums">
                                                    {formatPct(r.weight_pct)}%
                                                </span>
                                            </div>
                                        );
                                    })}
                                </div>
                                <p className="text-xs text-slate-600">
                                    <strong>Catatan:</strong> {first.change_notes ?? '-'}
                                </p>
                                <p className="text-[11px] text-slate-400">
                                    Oleh {first.created_by_name ?? 'Sistem'}
                                    {first.created_at ? ` · ${formatIdDate(first.created_at)}` : ''}
                                </p>
                            </div>
                        );
                    })
                )}
            </SlideOverDrawer>

            {/* MODAL 7: Confirm Targeted Weight Recalculation (CONFIRM Flow) */}
            <Modal
                open={recalcConfirm !== null}
                onClose={() => {
                    if (!recalcBusy) setRecalcConfirm(null);
                }}
                preventClose={recalcBusy}
                size="xl"
                tone={recalcConfirm?.is_stale ? 'warning' : 'default'}
                title="Konfirmasi Rekalkulasi Bobot KPI"
                subtitle={
                    recalcConfirm
                        ? `${recalcConfirm.profile_name} (${recalcConfirm.profile_code}) · Versi Bobot v${recalcConfirm.weight_version}`
                        : undefined
                }
                footer={
                    recalcConfirm && (
                        <div className="flex flex-wrap items-center justify-between gap-3 w-full">
                            <p className="text-[11px] text-slate-500">
                                Pembatalan hanya membatalkan rekalkulasi; bobot versi{' '}
                                <strong>v{recalcConfirm.weight_version}</strong> tetap tersimpan.
                            </p>
                            <div className="flex items-center gap-2 shrink-0">
                                <button
                                    type="button"
                                    disabled={recalcBusy}
                                    onClick={() => setRecalcConfirm(null)}
                                    className="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50 cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    form="confirm-weight-recalc-form"
                                    disabled={
                                        recalcBusy ||
                                        !canRunScoring ||
                                        recalcConfirm.is_stale ||
                                        selectedRecalcPeriodIds.length === 0
                                    }
                                    className="inline-flex items-center gap-1.5 rounded-lg bg-[#1E4D8C] px-4 py-2 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                                >
                                    <RefreshCw
                                        className={`w-3.5 h-3.5 ${recalcBusy ? 'animate-spin' : ''}`}
                                        aria-hidden="true"
                                    />
                                    <span>
                                        {recalcBusy
                                            ? 'Merekalkulasi...'
                                            : `Setujui dan Rekalkulasi (${selectedRecalcPeriodIds.length} Periode)`}
                                    </span>
                                </button>
                            </div>
                        </div>
                    )
                }
            >
                {recalcConfirm && (
                    <form
                        id="confirm-weight-recalc-form"
                        onSubmit={handleConfirmRecalculate}
                        className="space-y-4"
                    >
                        {/* Published Weight Metadata */}
                        <div className="rounded-xl border border-[#C7DCF5] bg-[#EEF4FC]/50 p-4 space-y-3">
                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                                <div>
                                    <p className="text-[10px] uppercase tracking-wider text-slate-500">
                                        Profil KPI
                                    </p>
                                    <p className="font-semibold text-slate-900 mt-0.5">
                                        {recalcConfirm.profile_name}
                                    </p>
                                    <p className="font-mono text-[11px] text-slate-500">
                                        {recalcConfirm.profile_code}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[10px] uppercase tracking-wider text-slate-500">
                                        Versi &amp; Tanggal Efektif
                                    </p>
                                    <p className="font-semibold text-slate-900 mt-0.5">
                                        Versi{' '}
                                        <span className="font-mono">
                                            v{recalcConfirm.weight_version}
                                        </span>{' '}
                                        · Efektif {formatIdDate(recalcConfirm.effective_date)}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[10px] uppercase tracking-wider text-slate-500">
                                        Catatan Perubahan
                                    </p>
                                    <p className="text-slate-700 mt-0.5">
                                        {recalcConfirm.change_notes || '-'}
                                    </p>
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center gap-1.5 pt-2 border-t border-[#D8E5F8]">
                                {recalcConfirm.weights
                                    .filter((w) => Number.parseFloat(w.weight_pct) > 0)
                                    .map((w) => (
                                        <span
                                            key={w.source_module}
                                            className="inline-flex items-center gap-1 rounded-md border border-[#C7DCF5] bg-white px-2 py-0.5 text-[11px] text-slate-700"
                                        >
                                            <span>{w.source_label}</span>
                                            <strong className="font-mono tabular-nums text-[#1E4D8C]">
                                                {formatPct(w.weight_pct)}%
                                            </strong>
                                        </span>
                                    ))}
                            </div>
                        </div>

                        {/* Stale Version Guard */}
                        {recalcConfirm.is_stale && (
                            <div className="rounded-xl border border-amber-300 bg-amber-50 p-3.5 text-xs text-amber-900 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div className="flex items-start gap-2">
                                    <AlertTriangle
                                        className="w-4 h-4 shrink-0 mt-0.5 text-amber-600"
                                        aria-hidden="true"
                                    />
                                    <p>
                                        Versi bobot profil ini telah berubah menjadi{' '}
                                        <strong>v{recalcConfirm.latest_version}</strong> setelah
                                        dialog dibuka. Muat ulang pratinjau sebelum menyetujui
                                        rekalkulasi.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={() =>
                                        loadWeightRecalcPreview(recalcConfirm.profile_id)
                                    }
                                    className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700 cursor-pointer shrink-0"
                                >
                                    Muat Ulang Pratinjau
                                </button>
                            </div>
                        )}

                        {/* Permission Guard */}
                        {!canRunScoring && (
                            <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 flex items-start gap-2">
                                <ShieldAlert
                                    className="w-4 h-4 shrink-0 mt-0.5 text-amber-600"
                                    aria-hidden="true"
                                />
                                <p>
                                    Akun Anda memiliki izin <code>kpi.manage</code> untuk menerbitkan
                                    bobot, namun membutuhkan izin <code>scoring.run</code> untuk
                                    menjalankan rekalkulasi. Minta admin scoring menyetujui dari menu
                                    ini.
                                </p>
                            </div>
                        )}

                        {/* Summary Stat Counters */}
                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                            <div className="rounded-lg border border-slate-200 bg-white px-3 py-2">
                                <p className="text-[10px] uppercase tracking-wider text-slate-500">
                                    Siap Direkalkulasi
                                </p>
                                <p className="mt-0.5 text-lg font-bold font-mono tabular-nums text-[#1E4D8C]">
                                    {recalcConfirm.recalculable_periods_count}
                                </p>
                            </div>
                            <div className="rounded-lg border border-slate-200 bg-white px-3 py-2">
                                <p className="text-[10px] uppercase tracking-wider text-slate-500">
                                    Karyawan Terdampak
                                </p>
                                <p className="mt-0.5 text-lg font-bold font-mono tabular-nums text-slate-900">
                                    {recalcConfirm.total_affected_employees}
                                </p>
                            </div>
                            <div className="rounded-lg border border-amber-200 bg-amber-50/50 px-3 py-2">
                                <p className="text-[10px] uppercase tracking-wider text-amber-700">
                                    Perlu Reopen Resmi
                                </p>
                                <p className="mt-0.5 text-lg font-bold font-mono tabular-nums text-amber-800">
                                    {recalcConfirm.locked_periods_count}
                                </p>
                            </div>
                            <div className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                                <p className="text-[10px] uppercase tracking-wider text-slate-500">
                                    Sebelum Tgl Efektif
                                </p>
                                <p className="mt-0.5 text-lg font-bold font-mono tabular-nums text-slate-600">
                                    {recalcConfirm.unaffected_before_effective_count}
                                </p>
                            </div>
                        </div>

                        {/* Affected Periods Table */}
                        <div className="space-y-1.5">
                            <div className="flex items-center justify-between gap-2">
                                <p className="text-xs font-semibold text-slate-800">
                                    Daftar Periode Terdampak (Hanya Karyawan Profil{' '}
                                    {recalcConfirm.profile_code})
                                </p>
                                <span className="text-[11px] text-slate-500">
                                    Profil lain tidak akan disentuh
                                </span>
                            </div>

                            {recalcConfirm.periods.length === 0 ? (
                                <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs text-slate-600">
                                    Tidak ada periode penilaian dengan tanggal akhir &ge;{' '}
                                    <strong>{formatIdDate(recalcConfirm.effective_date)}</strong>{' '}
                                    yang dikendalikan versi v{recalcConfirm.weight_version}. Versi
                                    bobot sudah tersimpan dan akan otomatis digunakan pada periode
                                    mendatang.
                                </div>
                            ) : (
                                <div className="overflow-x-auto rounded-lg border border-slate-200">
                                    <table className="w-full text-left text-xs">
                                        <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-3 py-2 w-8">Pilih</th>
                                                <th className="px-3 py-2">Periode</th>
                                                <th className="px-3 py-2">Status</th>
                                                <th className="px-3 py-2 text-right">
                                                    Karyawan Profil Ini
                                                </th>
                                                <th className="px-3 py-2">Keterangan</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {recalcConfirm.periods.map((p) => {
                                                const checked = selectedRecalcPeriodIds.includes(
                                                    p.period_id,
                                                );
                                                return (
                                                    <tr
                                                        key={p.period_id}
                                                        className={
                                                            p.requires_reopen
                                                                ? 'bg-amber-50/40'
                                                                : ''
                                                        }
                                                    >
                                                        <td className="px-3 py-2.5 align-top">
                                                            <input
                                                                type="checkbox"
                                                                disabled={
                                                                    !p.can_recalculate || recalcBusy
                                                                }
                                                                checked={checked}
                                                                onChange={() =>
                                                                    toggleRecalcPeriod(p.period_id)
                                                                }
                                                                aria-label={`Pilih periode ${p.name}`}
                                                                className="h-4 w-4 rounded border-slate-300 text-[#1E4D8C] focus:ring-[#1E4D8C] disabled:opacity-40 cursor-pointer"
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2.5 align-top">
                                                            <p className="font-semibold text-slate-900">
                                                                {p.name}
                                                            </p>
                                                            <p className="text-[11px] font-mono text-slate-500">
                                                                {p.code} · {formatIdDate(p.start_date)}{' '}
                                                                – {formatIdDate(p.end_date)}
                                                            </p>
                                                        </td>
                                                        <td className="px-3 py-2.5 align-top">
                                                            <span
                                                                className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ${
                                                                    p.status === 'locked'
                                                                        ? 'bg-amber-100 text-amber-800'
                                                                        : p.status === 'reopened'
                                                                          ? 'bg-indigo-100 text-indigo-800'
                                                                          : 'bg-emerald-50 text-emerald-700'
                                                                }`}
                                                            >
                                                                {p.status === 'locked' && (
                                                                    <Lock
                                                                        className="w-2.5 h-2.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                )}
                                                                {p.status}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2.5 text-right align-top font-mono tabular-nums text-slate-900">
                                                            {p.affected_employees_count}
                                                        </td>
                                                        <td className="px-3 py-2.5 align-top text-slate-600">
                                                            <p>{p.reason}</p>
                                                            {p.requires_reopen && (
                                                                <Link
                                                                    href="/periods"
                                                                    className="mt-1 inline-block text-[11px] font-semibold text-amber-800 underline hover:text-amber-950"
                                                                >
                                                                    Buka Manajemen Periode untuk
                                                                    Reopen Resmi →
                                                                </Link>
                                                            )}
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>

                        {/* Approval Reason */}
                        {recalcConfirm.recalculable_periods_count > 0 && (
                            <div>
                                <label
                                    htmlFor="recalc-reason"
                                    className="block text-xs font-medium text-slate-700 mb-1"
                                >
                                    Catatan Persetujuan Rekalkulasi (Dicatat di Audit Log)
                                </label>
                                <input
                                    id="recalc-reason"
                                    type="text"
                                    value={recalcReason}
                                    disabled={recalcBusy}
                                    onChange={(e) => setRecalcReason(e.target.value)}
                                    placeholder={`Persetujuan rekalkulasi bobot ${recalcConfirm.profile_code} v${recalcConfirm.weight_version}`}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs text-slate-900 focus:border-[#1E4D8C] focus:outline-none focus:ring-1 focus:ring-[#1E4D8C]"
                                />
                            </div>
                        )}
                    </form>
                )}
            </Modal>

            <CircularProgressOverlay
                open={dynSync.open}
                percent={dynSync.percent}
                indeterminate={dynSync.percent <= 4 && !dynSync.total}
                title={dynSync.title}
                subtitle={dynSync.subtitle}
                processed={dynSync.processed}
                total={dynSync.total}
                complete={dynSync.complete}
                pending={dynSync.pending}
                currentItem={dynSync.currentItem}
            />
        </div>
    );
}
