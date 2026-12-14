import { Head, router, usePage } from '@inertiajs/react';
import { ChevronDown, ChevronRight, Search, X } from 'lucide-react';
import { Fragment, useMemo, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import InfoTooltip from '../../components/InfoTooltip';
import Modal from '../../components/Modal';
import { useLiveSearch } from '../../lib/useLiveSearch';

interface DepartmentRow {
    id: number;
    code: string;
    name: string;
    parent_id: number | null;
    parent_name: string | null;
    description: string | null;
    is_active: boolean;
    active_employees_count: number;
}

interface SectionRow {
    id: number;
    department_id: number;
    department_name: string;
    code: string;
    name: string;
    description: string | null;
    is_active: boolean;
    active_employees_count: number;
}

interface PositionRow {
    id: number;
    department_id: number;
    department_name: string;
    section_id: number | null;
    section_name: string | null;
    code: string;
    name: string;
    level: number;
    job_family: string;
    description: string | null;
    is_active: boolean;
    active_employees_count: number;
}

interface WorkLocationRow {
    id: number;
    code: string;
    name: string;
    address: string | null;
    city: string | null;
    is_active: boolean;
    active_employees_count: number;
}

interface PageProps {
    canManage: boolean;
    filters: { tab: string; search: string };
    departments: DepartmentRow[];
    sections: SectionRow[];
    positions: PositionRow[];
    locations: WorkLocationRow[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

type ModalMode =
    | { kind: 'department'; row: DepartmentRow | null }
    | { kind: 'section'; row: SectionRow | null }
    | { kind: 'position'; row: PositionRow | null }
    | { kind: 'location'; row: WorkLocationRow | null }
    | null;

const JOB_FAMILIES = [
    'production_sewing',
    'production_cutting',
    'production_finishing',
    'production_packing',
    'qc_inspector',
    'ie_staff',
    'maintenance_tech',
    'warehouse_staff',
    'sample_maker',
    'ppic_staff',
    'hrd_staff',
    'hse_officer',
    'security',
    'admin_staff',
    'general_affairs',
    'general',
];

const JOB_FAMILY_LABELS: Record<string, string> = {
    production_sewing: 'Produksi Sewing',
    production_cutting: 'Produksi Cutting',
    production_finishing: 'Produksi Finishing',
    production_packing: 'Produksi Packing',
    qc_inspector: 'Kualitas / QC',
    ie_staff: 'IE & Skill',
    maintenance_tech: 'Mekanik / Maintenance',
    warehouse_staff: 'Gudang / Warehouse',
    sample_maker: 'Sample',
    ppic_staff: 'PPIC',
    hrd_staff: 'HRD',
    hse_officer: 'K3 / HSE',
    security: 'Keamanan',
    admin_staff: 'Administrasi',
    general_affairs: 'Umum / GA',
    general: 'Umum',
};

function jobFamilyLabel(key: string): string {
    return JOB_FAMILY_LABELS[key] ?? key.replace(/_/g, ' ');
}

interface GroupedPosition {
    key: string;
    name: string;
    job_family: string;
    level: number;
    total_active_employees: number;
    department_count: number;
    department_preview: string;
    active_rows: number;
    total_rows: number;
    items: PositionRow[];
}

export default function OrganizationIndex({
    canManage,
    filters,
    departments,
    sections,
    positions,
    locations,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;

    const [search, setSearch] = useState(filters.search);
    const [showEmptyDepts, setShowEmptyDepts] = useState(false);
    const [groupPositions, setGroupPositions] = useState(true);
    const [showEmptyPositions, setShowEmptyPositions] = useState(false);
    const [expandedPosKeys, setExpandedPosKeys] = useState<Record<string, boolean>>({});
    const [modal, setModal] = useState<ModalMode>(null);
    const [busy, setBusy] = useState(false);

    const emptyDeptCount = useMemo(
        () => departments.filter((d) => d.active_employees_count <= 0).length,
        [departments],
    );
    const visibleDepartments = useMemo(
        () =>
            showEmptyDepts
                ? departments
                : departments.filter((d) => d.active_employees_count > 0),
        [departments, showEmptyDepts],
    );

    const allGroupedPositions = useMemo<GroupedPosition[]>(() => {
        const map = new Map<string, PositionRow[]>();
        for (const p of positions) {
            const key = p.name.trim().toUpperCase();
            const bucket = map.get(key);
            if (bucket) bucket.push(p);
            else map.set(key, [p]);
        }

        const groups: GroupedPosition[] = [];
        for (const [key, items] of map.entries()) {
            const sorted = [...items].sort(
                (a, b) =>
                    b.active_employees_count - a.active_employees_count ||
                    a.department_name.localeCompare(b.department_name),
            );
            const primary = sorted[0];
            const totalActive = items.reduce((sum, x) => sum + x.active_employees_count, 0);
            const uniqueDepts = Array.from(
                new Set(items.map((x) => x.department_name).filter(Boolean)),
            );
            const preview =
                uniqueDepts.length <= 2
                    ? uniqueDepts.join(', ')
                    : `${uniqueDepts.slice(0, 2).join(', ')} +${uniqueDepts.length - 2} lainnya`;
            groups.push({
                key,
                name: primary.name.trim(),
                job_family: primary.job_family,
                level: primary.level,
                total_active_employees: totalActive,
                department_count: uniqueDepts.length,
                department_preview: preview,
                active_rows: items.filter((x) => x.is_active).length,
                total_rows: items.length,
                items: sorted,
            });
        }

        return groups.sort(
            (a, b) =>
                b.total_active_employees - a.total_active_employees ||
                a.name.localeCompare(b.name),
        );
    }, [positions]);

    const emptyGroupedPosCount = useMemo(
        () => allGroupedPositions.filter((g) => g.total_active_employees <= 0).length,
        [allGroupedPositions],
    );

    const visibleGroupedPositions = useMemo(
        () =>
            showEmptyPositions
                ? allGroupedPositions
                : allGroupedPositions.filter((g) => g.total_active_employees > 0),
        [allGroupedPositions, showEmptyPositions],
    );

    const emptyFlatPosCount = useMemo(
        () => positions.filter((p) => p.active_employees_count <= 0).length,
        [positions],
    );

    const visibleFlatPositions = useMemo(
        () =>
            showEmptyPositions
                ? positions
                : positions.filter((p) => p.active_employees_count > 0),
        [positions, showEmptyPositions],
    );

    // Form state shared cleanly across modal types
    const [fCode, setFCode] = useState('');
    const [fName, setFName] = useState('');
    const [fDeptId, setFDeptId] = useState<string>('');
    const [fSecId, setFSecId] = useState<string>('');
    const [fParentId, setFParentId] = useState<string>('');
    const [fLevel, setFLevel] = useState<string>('1');
    const [fJobFamily, setFJobFamily] = useState<string>('general');
    const [fAddress, setFAddress] = useState('');
    const [fCity, setFCity] = useState('');
    const [fDesc, setFDesc] = useState('');
    const [fActive, setFActive] = useState(true);

    function visitOrg(tab: string, q: string, replace = false) {
        const params: Record<string, string> = {};
        if (tab !== 'departments') params.tab = tab;
        if (q.trim()) params.search = q.trim();
        router.get('/organization', params, { preserveState: true, preserveScroll: true, replace });
    }

    useLiveSearch(search, filters.search, (next) => {
        visitOrg(filters.tab, next, true);
    });

    function openCreateModal() {
        setFCode('');
        setFName('');
        setFDeptId(departments[0] ? String(departments[0].id) : '');
        setFSecId('');
        setFParentId('');
        setFLevel('1');
        setFJobFamily('general');
        setFAddress('');
        setFCity('');
        setFDesc('');
        setFActive(true);

        if (filters.tab === 'departments') setModal({ kind: 'department', row: null });
        else if (filters.tab === 'sections') setModal({ kind: 'section', row: null });
        else if (filters.tab === 'positions') setModal({ kind: 'position', row: null });
        else setModal({ kind: 'location', row: null });
    }

    function openEditDepartment(row: DepartmentRow) {
        setFCode(row.code);
        setFName(row.name);
        setFParentId(row.parent_id ? String(row.parent_id) : '');
        setFDesc(row.description ?? '');
        setFActive(row.is_active);
        setModal({ kind: 'department', row });
    }

    function openEditSection(row: SectionRow) {
        setFCode(row.code);
        setFName(row.name);
        setFDeptId(String(row.department_id));
        setFDesc(row.description ?? '');
        setFActive(row.is_active);
        setModal({ kind: 'section', row });
    }

    function openEditPosition(row: PositionRow) {
        setFCode(row.code);
        setFName(row.name);
        setFDeptId(String(row.department_id));
        setFSecId(row.section_id ? String(row.section_id) : '');
        setFLevel(String(row.level));
        setFJobFamily(row.job_family);
        setFDesc(row.description ?? '');
        setFActive(row.is_active);
        setModal({ kind: 'position', row });
    }

    function openEditLocation(row: WorkLocationRow) {
        setFCode(row.code);
        setFName(row.name);
        setFAddress(row.address ?? '');
        setFCity(row.city ?? '');
        setFActive(row.is_active);
        setModal({ kind: 'location', row });
    }

    function submitModal(e: React.FormEvent) {
        e.preventDefault();
        if (!modal) return;
        setBusy(true);

        const opts = {
            preserveScroll: true,
            onFinish: () => setBusy(false),
            onSuccess: () => setModal(null),
        };

        if (modal.kind === 'department') {
            router.post(
                '/organization/departments',
                {
                    id: modal.row?.id ?? null,
                    code: fCode,
                    name: fName,
                    parent_id: fParentId ? Number(fParentId) : null,
                    description: fDesc || null,
                    is_active: fActive,
                },
                opts,
            );
        } else if (modal.kind === 'section') {
            router.post(
                '/organization/sections',
                {
                    id: modal.row?.id ?? null,
                    department_id: Number(fDeptId),
                    code: fCode,
                    name: fName,
                    description: fDesc || null,
                    is_active: fActive,
                },
                opts,
            );
        } else if (modal.kind === 'position') {
            router.post(
                '/organization/positions',
                {
                    id: modal.row?.id ?? null,
                    department_id: Number(fDeptId),
                    section_id: fSecId ? Number(fSecId) : null,
                    code: fCode,
                    name: fName,
                    level: Number(fLevel) || 1,
                    job_family: fJobFamily,
                    description: fDesc || null,
                    is_active: fActive,
                },
                opts,
            );
        } else {
            router.post(
                '/organization/locations',
                {
                    id: modal.row?.id ?? null,
                    code: fCode,
                    name: fName,
                    address: fAddress || null,
                    city: fCity || null,
                    is_active: fActive,
                },
                opts,
            );
        }
    }

    function toggleStatus(endpoint: string) {
        router.post(endpoint, {}, { preserveScroll: true });
    }

    const tabs = [
        { id: 'departments', label: `Departemen (${visibleDepartments.length})` },
        { id: 'sections', label: `Bagian / Section (${sections.length})` },
        { id: 'positions', label: `Jabatan (${visibleGroupedPositions.length})` },
        { id: 'locations', label: `Lokasi Kerja (${locations.length})` },
    ];

    const firstError = Object.values(errors)[0] ?? null;

    return (
        <>
            <Head title="Struktur Organisasi — EPMS | PT YoungHyun Star" />
            <div className="min-h-screen bg-slate-50 text-slate-900">
                <AppHeader active="organization" />

                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div className="flex items-center gap-2">
                            <h1 className="text-xl font-semibold text-slate-900">
                                Struktur Organisasi
                            </h1>
                            <InfoTooltip text="Kelola master Departemen/Line, Bagian, Jabatan, dan Lokasi Kerja PT YoungHyun Star." />
                        </div>

                        {canManage && (
                            <button
                                type="button"
                                onClick={openCreateModal}
                                className="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                            >
                                + Tambah Data
                            </button>
                        )}
                    </div>

                    {toast && (
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-900">
                            {toast}
                        </div>
                    )}
                    {firstError && !modal && (
                        <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-xs font-medium text-red-900">
                            {firstError}
                        </div>
                    )}

                    <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
                        <div className="border-b border-slate-200 px-4 pt-3 flex flex-wrap items-center justify-between gap-3">
                            <div className="flex flex-wrap gap-1">
                                {tabs.map((t) => (
                                    <button
                                        key={t.id}
                                        type="button"
                                        onClick={() => visitOrg(t.id, search)}
                                        className={`px-3 py-2 text-xs font-semibold border-b-2 cursor-pointer ${
                                            filters.tab === t.id
                                                ? 'border-indigo-600 text-indigo-700'
                                                : 'border-transparent text-slate-500 hover:text-slate-800'
                                        }`}
                                    >
                                        {t.label}
                                    </button>
                                ))}
                            </div>

                            <div className="flex flex-wrap items-center gap-2 pb-3">
                                {filters.tab === 'departments' && emptyDeptCount > 0 && (
                                    <button
                                        type="button"
                                        onClick={() => setShowEmptyDepts((v) => !v)}
                                        className={`rounded-lg border px-2.5 py-1.5 text-[11px] font-medium cursor-pointer transition-colors ${
                                            showEmptyDepts
                                                ? 'border-[#1E4D8C] bg-[#EEF4FC] text-[#1E4D8C]'
                                                : 'border-slate-300 bg-white text-slate-600 hover:bg-slate-50'
                                        }`}
                                    >
                                        {showEmptyDepts
                                            ? `Sembunyikan departemen kosong (${emptyDeptCount})`
                                            : `Tampilkan departemen kosong (${emptyDeptCount})`}
                                    </button>
                                )}
                                {filters.tab === 'positions' && (
                                    <>
                                        <button
                                            type="button"
                                            onClick={() => setGroupPositions((v) => !v)}
                                            className={`rounded-lg border px-2.5 py-1.5 text-[11px] font-medium cursor-pointer transition-colors ${
                                                !groupPositions
                                                    ? 'border-[#1E4D8C] bg-[#EEF4FC] text-[#1E4D8C]'
                                                    : 'border-slate-300 bg-white text-slate-600 hover:bg-slate-50'
                                            }`}
                                        >
                                            {groupPositions
                                                ? `Lihat per Departemen (${visibleFlatPositions.length})`
                                                : `Ringkas per Jabatan (${visibleGroupedPositions.length})`}
                                        </button>
                                        {(groupPositions ? emptyGroupedPosCount : emptyFlatPosCount) >
                                            0 && (
                                            <button
                                                type="button"
                                                onClick={() => setShowEmptyPositions((v) => !v)}
                                                className={`rounded-lg border px-2.5 py-1.5 text-[11px] font-medium cursor-pointer transition-colors ${
                                                    showEmptyPositions
                                                        ? 'border-[#1E4D8C] bg-[#EEF4FC] text-[#1E4D8C]'
                                                        : 'border-slate-300 bg-white text-slate-600 hover:bg-slate-50'
                                                }`}
                                            >
                                                {showEmptyPositions
                                                    ? `Sembunyikan kosong (${groupPositions ? emptyGroupedPosCount : emptyFlatPosCount})`
                                                    : `Tampilkan kosong (${groupPositions ? emptyGroupedPosCount : emptyFlatPosCount})`}
                                            </button>
                                        )}
                                    </>
                                )}
                                <div className="relative flex items-center">
                                    <Search
                                        className="pointer-events-none absolute left-2.5 h-3.5 w-3.5 text-slate-400"
                                        aria-hidden="true"
                                    />
                                    <input
                                        type="text"
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                        placeholder="Cari kode atau nama..."
                                        className="rounded-lg border border-slate-300 bg-white pl-8 pr-7 py-1.5 text-xs w-52 focus:border-[#1E4D8C] focus:outline-none focus:ring-1 focus:ring-[#1E4D8C]"
                                    />
                                    {search && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSearch('');
                                                visitOrg(filters.tab, '', true);
                                            }}
                                            aria-label="Hapus pencarian"
                                            className="absolute right-2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                        >
                                            <X className="h-3.5 w-3.5" />
                                        </button>
                                    )}
                                </div>
                            </div>
                        </div>

                        {/* Departments Table */}
                        {filters.tab === 'departments' && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Kode</th>
                                            <th className="px-4 py-3">Nama Departemen</th>
                                            <th className="px-4 py-3">Induk</th>
                                            <th className="px-4 py-3 text-center">Karyawan Aktif</th>
                                            <th className="px-4 py-3 text-center">Status</th>
                                            {canManage && <th className="px-4 py-3 text-right">Aksi</th>}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {visibleDepartments.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={canManage ? 6 : 5}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Tidak ada departemen dengan karyawan aktif yang sesuai filter.
                                                </td>
                                            </tr>
                                        ) : (
                                        visibleDepartments.map((d) => (
                                            <tr key={d.id} className="hover:bg-slate-50/70">
                                                <td className="px-4 py-2.5 font-mono font-semibold text-indigo-700">
                                                    {d.code}
                                                </td>
                                                <td className="px-4 py-2.5 font-semibold text-slate-900">
                                                    {d.name}
                                                </td>
                                                <td className="px-4 py-2.5 text-slate-600">
                                                    {d.parent_name ?? '—'}
                                                </td>
                                                <td className="px-4 py-2.5 text-center font-mono tabular-nums">
                                                    {d.active_employees_count}
                                                </td>
                                                <td className="px-4 py-2.5 text-center">
                                                    <span
                                                        className={`inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ${
                                                            d.is_active
                                                                ? 'bg-emerald-50 text-emerald-700'
                                                                : 'bg-slate-100 text-slate-500'
                                                        }`}
                                                    >
                                                        {d.is_active ? 'Aktif' : 'Nonaktif'}
                                                    </span>
                                                </td>
                                                {canManage && (
                                                    <td className="px-4 py-2.5 text-right space-x-2">
                                                        <button
                                                            type="button"
                                                            onClick={() => openEditDepartment(d)}
                                                            className="text-indigo-600 hover:underline font-medium cursor-pointer"
                                                        >
                                                            Ubah
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                toggleStatus(
                                                                    `/organization/departments/${d.id}/toggle`,
                                                                )
                                                            }
                                                            className="text-slate-600 hover:underline font-medium cursor-pointer"
                                                        >
                                                            {d.is_active ? 'Nonaktifkan' : 'Aktifkan'}
                                                        </button>
                                                    </td>
                                                )}
                                            </tr>
                                        ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {/* Sections Table */}
                        {filters.tab === 'sections' && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Kode</th>
                                            <th className="px-4 py-3">Nama Bagian</th>
                                            <th className="px-4 py-3">Departemen</th>
                                            <th className="px-4 py-3 text-center">Karyawan Aktif</th>
                                            <th className="px-4 py-3 text-center">Status</th>
                                            {canManage && <th className="px-4 py-3 text-right">Aksi</th>}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {sections.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={canManage ? 6 : 5}
                                                    className="px-4 py-8 text-center text-slate-500"
                                                >
                                                    Belum ada data bagian / section.
                                                </td>
                                            </tr>
                                        ) : (
                                            sections.map((s) => (
                                                <tr key={s.id} className="hover:bg-slate-50/70">
                                                    <td className="px-4 py-2.5 font-mono font-semibold text-indigo-700">
                                                        {s.code}
                                                    </td>
                                                    <td className="px-4 py-2.5 font-semibold text-slate-900">
                                                        {s.name}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-slate-600">
                                                        {s.department_name}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-center font-mono tabular-nums">
                                                        {s.active_employees_count}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-center">
                                                        <span
                                                            className={`inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ${
                                                                s.is_active
                                                                    ? 'bg-emerald-50 text-emerald-700'
                                                                    : 'bg-slate-100 text-slate-500'
                                                            }`}
                                                        >
                                                            {s.is_active ? 'Aktif' : 'Nonaktif'}
                                                        </span>
                                                    </td>
                                                    {canManage && (
                                                        <td className="px-4 py-2.5 text-right space-x-2">
                                                            <button
                                                                type="button"
                                                                onClick={() => openEditSection(s)}
                                                                className="text-indigo-600 hover:underline font-medium cursor-pointer"
                                                            >
                                                                Ubah
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    toggleStatus(
                                                                        `/organization/sections/${s.id}/toggle`,
                                                                    )
                                                                }
                                                                className="text-slate-600 hover:underline font-medium cursor-pointer"
                                                            >
                                                                {s.is_active ? 'Nonaktifkan' : 'Aktifkan'}
                                                            </button>
                                                        </td>
                                                    )}
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {/* Positions Table */}
                        {filters.tab === 'positions' && (
                            <div className="overflow-x-auto">
                                {groupPositions ? (
                                    <table className="w-full text-left text-xs">
                                        <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-4 py-3">
                                                    <span className="inline-flex items-center gap-1.5">
                                                        <span>Nama Jabatan</span>
                                                        <InfoTooltip text="Jabatan dengan nama yang sama di berbagai departemen/line digabung jadi 1 baris agar jumlah jabatan mudah dihitung. Klik baris untuk melihat rincian per departemen." />
                                                    </span>
                                                </th>
                                                <th className="px-4 py-3">Rumpun Jabatan</th>
                                                <th className="px-4 py-3 text-center">Level</th>
                                                <th className="px-4 py-3">Penempatan Departemen</th>
                                                <th className="px-4 py-3 text-center">Karyawan Aktif</th>
                                                <th className="px-4 py-3 text-right">Rincian</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {visibleGroupedPositions.length === 0 ? (
                                                <tr>
                                                    <td
                                                        colSpan={6}
                                                        className="px-4 py-8 text-center text-slate-500"
                                                    >
                                                        Tidak ada jabatan yang cocok dengan pencarian.
                                                    </td>
                                                </tr>
                                            ) : (
                                                visibleGroupedPositions.map((g) => {
                                                    const isOpen = Boolean(expandedPosKeys[g.key]);
                                                    return (
                                                        <Fragment key={g.key}>
                                                            <tr
                                                                onClick={() =>
                                                                    setExpandedPosKeys((prev) => ({
                                                                        ...prev,
                                                                        [g.key]: !prev[g.key],
                                                                    }))
                                                                }
                                                                className="hover:bg-slate-50/80 cursor-pointer"
                                                            >
                                                                <td className="px-4 py-2.5 font-semibold text-slate-900">
                                                                    <div className="flex items-center gap-2">
                                                                        {isOpen ? (
                                                                            <ChevronDown
                                                                                className="w-3.5 h-3.5 text-slate-400 shrink-0"
                                                                                aria-hidden="true"
                                                                            />
                                                                        ) : (
                                                                            <ChevronRight
                                                                                className="w-3.5 h-3.5 text-slate-400 shrink-0"
                                                                                aria-hidden="true"
                                                                            />
                                                                        )}
                                                                        <span>{g.name}</span>
                                                                    </div>
                                                                </td>
                                                                <td className="px-4 py-2.5 text-slate-600">
                                                                    {jobFamilyLabel(g.job_family)}
                                                                </td>
                                                                <td className="px-4 py-2.5 text-center font-mono text-slate-600">
                                                                    L{g.level}
                                                                </td>
                                                                <td className="px-4 py-2.5 text-slate-600">
                                                                    <span className="font-medium text-slate-800">
                                                                        {g.department_count} dept
                                                                    </span>
                                                                    <span className="text-slate-400 mx-1">·</span>
                                                                    <span className="text-[11px] text-slate-500">
                                                                        {g.department_preview}
                                                                    </span>
                                                                </td>
                                                                <td className="px-4 py-2.5 text-center font-mono font-semibold tabular-nums text-slate-900">
                                                                    {g.total_active_employees.toLocaleString('id-ID')}
                                                                </td>
                                                                <td className="px-4 py-2.5 text-right">
                                                                    <span className="text-[#1E4D8C] hover:underline font-medium">
                                                                        {isOpen
                                                                            ? 'Tutup'
                                                                            : `${g.total_rows} unit`}
                                                                    </span>
                                                                </td>
                                                            </tr>
                                                            {isOpen && (
                                                                <tr key={`${g.key}-detail`} className="bg-slate-50/70">
                                                                    <td colSpan={6} className="px-6 py-3">
                                                                        <div className="rounded-lg border border-slate-200 bg-white overflow-hidden">
                                                                            <table className="w-full text-left text-[11px]">
                                                                                <thead className="bg-slate-50 border-b border-slate-200 text-[10px] uppercase text-slate-500">
                                                                                    <tr>
                                                                                        <th className="px-3 py-2">Kode</th>
                                                                                        <th className="px-3 py-2">Departemen / Bagian</th>
                                                                                        <th className="px-3 py-2 text-center">Karyawan Aktif</th>
                                                                                        <th className="px-3 py-2 text-center">Status</th>
                                                                                        {canManage && (
                                                                                            <th className="px-3 py-2 text-right">Aksi</th>
                                                                                        )}
                                                                                    </tr>
                                                                                </thead>
                                                                                <tbody className="divide-y divide-slate-100">
                                                                                    {g.items.map((p) => (
                                                                                        <tr key={p.id} className="hover:bg-slate-50/60">
                                                                                            <td className="px-3 py-2 font-mono text-indigo-700">
                                                                                                {p.code}
                                                                                            </td>
                                                                                            <td className="px-3 py-2 text-slate-700">
                                                                                                {p.department_name}
                                                                                                {p.section_name ? ` / ${p.section_name}` : ''}
                                                                                            </td>
                                                                                            <td className="px-3 py-2 text-center font-mono tabular-nums">
                                                                                                {p.active_employees_count}
                                                                                            </td>
                                                                                            <td className="px-3 py-2 text-center">
                                                                                                <span
                                                                                                    className={`inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ${
                                                                                                        p.is_active
                                                                                                            ? 'bg-emerald-50 text-emerald-700'
                                                                                                            : 'bg-slate-100 text-slate-500'
                                                                                                    }`}
                                                                                                >
                                                                                                    {p.is_active ? 'Aktif' : 'Nonaktif'}
                                                                                                </span>
                                                                                            </td>
                                                                                            {canManage && (
                                                                                                <td className="px-3 py-2 text-right space-x-2">
                                                                                                    <button
                                                                                                        type="button"
                                                                                                        onClick={(e) => {
                                                                                                            e.stopPropagation();
                                                                                                            openEditPosition(p);
                                                                                                        }}
                                                                                                        className="text-indigo-600 hover:underline font-medium cursor-pointer"
                                                                                                    >
                                                                                                        Ubah
                                                                                                    </button>
                                                                                                    <button
                                                                                                        type="button"
                                                                                                        onClick={(e) => {
                                                                                                            e.stopPropagation();
                                                                                                            toggleStatus(
                                                                                                                `/organization/positions/${p.id}/toggle`,
                                                                                                            );
                                                                                                        }}
                                                                                                        className="text-slate-600 hover:underline font-medium cursor-pointer"
                                                                                                    >
                                                                                                        {p.is_active ? 'Nonaktifkan' : 'Aktifkan'}
                                                                                                    </button>
                                                                                                </td>
                                                                                            )}
                                                                                        </tr>
                                                                                    ))}
                                                                                </tbody>
                                                                            </table>
                                                                        </div>
                                                                    </td>
                                                                </tr>
                                                            )}
                                                        </Fragment>
                                                    );
                                                })
                                            )}
                                        </tbody>
                                    </table>
                                ) : (
                                    <table className="w-full text-left text-xs">
                                        <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                            <tr>
                                                <th className="px-4 py-3">Kode</th>
                                                <th className="px-4 py-3">Nama Jabatan</th>
                                                <th className="px-4 py-3">Departemen</th>
                                                <th className="px-4 py-3">Rumpun Jabatan</th>
                                                <th className="px-4 py-3 text-center">Lv</th>
                                                <th className="px-4 py-3 text-center">Aktif</th>
                                                {canManage && <th className="px-4 py-3 text-right">Aksi</th>}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {visibleFlatPositions.map((p) => (
                                                <tr key={p.id} className="hover:bg-slate-50/70">
                                                    <td className="px-4 py-2.5 font-mono text-[11px] text-indigo-700">
                                                        {p.code}
                                                    </td>
                                                    <td className="px-4 py-2.5 font-semibold text-slate-900">
                                                        {p.name}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-slate-600">
                                                        {p.department_name}
                                                        {p.section_name ? ` / ${p.section_name}` : ''}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-slate-600">
                                                        {jobFamilyLabel(p.job_family)}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-center font-mono">
                                                        L{p.level}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-center font-mono tabular-nums">
                                                        {p.active_employees_count}
                                                    </td>
                                                    {canManage && (
                                                        <td className="px-4 py-2.5 text-right space-x-2">
                                                            <button
                                                                type="button"
                                                                onClick={() => openEditPosition(p)}
                                                                className="text-indigo-600 hover:underline font-medium cursor-pointer"
                                                            >
                                                                Ubah
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    toggleStatus(
                                                                        `/organization/positions/${p.id}/toggle`,
                                                                    )
                                                                }
                                                                className="text-slate-600 hover:underline font-medium cursor-pointer"
                                                            >
                                                                {p.is_active ? 'Nonaktifkan' : 'Aktifkan'}
                                                            </button>
                                                        </td>
                                                    )}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                )}
                            </div>
                        )}

                        {/* Locations Table */}
                        {filters.tab === 'locations' && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Kode</th>
                                            <th className="px-4 py-3">Nama Lokasi</th>
                                            <th className="px-4 py-3">Kota</th>
                                            <th className="px-4 py-3 text-center">Karyawan Aktif</th>
                                            <th className="px-4 py-3 text-center">Status</th>
                                            {canManage && <th className="px-4 py-3 text-right">Aksi</th>}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {locations.map((w) => (
                                            <tr key={w.id} className="hover:bg-slate-50/70">
                                                <td className="px-4 py-2.5 font-mono font-semibold text-indigo-700">
                                                    {w.code}
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <p className="font-semibold text-slate-900">
                                                        {w.name}
                                                    </p>
                                                    {w.address && (
                                                        <p className="text-[11px] text-slate-500">
                                                            {w.address}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-4 py-2.5 text-slate-600">
                                                    {w.city ?? '—'}
                                                </td>
                                                <td className="px-4 py-2.5 text-center font-mono tabular-nums">
                                                    {w.active_employees_count}
                                                </td>
                                                <td className="px-4 py-2.5 text-center">
                                                    <span
                                                        className={`inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ${
                                                            w.is_active
                                                                ? 'bg-emerald-50 text-emerald-700'
                                                                : 'bg-slate-100 text-slate-500'
                                                        }`}
                                                    >
                                                        {w.is_active ? 'Aktif' : 'Nonaktif'}
                                                    </span>
                                                </td>
                                                {canManage && (
                                                    <td className="px-4 py-2.5 text-right space-x-2">
                                                        <button
                                                            type="button"
                                                            onClick={() => openEditLocation(w)}
                                                            className="text-indigo-600 hover:underline font-medium cursor-pointer"
                                                        >
                                                            Ubah
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                toggleStatus(
                                                                    `/organization/locations/${w.id}/toggle`,
                                                                )
                                                            }
                                                            className="text-slate-600 hover:underline font-medium cursor-pointer"
                                                        >
                                                            {w.is_active ? 'Nonaktifkan' : 'Aktifkan'}
                                                        </button>
                                                    </td>
                                                )}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>
                </main>
            </div>

            <Modal
                open={modal !== null}
                onClose={() => setModal(null)}
                preventClose={busy}
                size="sm"
                title={
                    modal
                        ? `${modal.row ? 'Ubah' : 'Tambah'} ${
                              modal.kind === 'department'
                                  ? 'Departemen'
                                  : modal.kind === 'section'
                                    ? 'Bagian / Section'
                                    : modal.kind === 'position'
                                      ? 'Jabatan'
                                      : 'Lokasi Kerja'
                          }`
                        : ''
                }
            >
                {modal && (
                    <form onSubmit={submitModal} className="space-y-3.5">
                            {firstError && (
                                <p className="rounded-lg bg-red-50 border border-red-200 p-2.5 text-red-800">
                                    {firstError}
                                </p>
                            )}

                            {(modal.kind === 'section' || modal.kind === 'position') && (
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Departemen *
                                    </label>
                                    <select
                                        required
                                        value={fDeptId}
                                        onChange={(e) => {
                                            setFDeptId(e.target.value);
                                            setFSecId('');
                                        }}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                    >
                                        {departments.map((d) => (
                                            <option key={d.id} value={d.id}>
                                                {d.name} ({d.code})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            {modal.kind === 'position' && (
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Bagian / Section (Opsional)
                                    </label>
                                    <select
                                        value={fSecId}
                                        onChange={(e) => setFSecId(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                    >
                                        <option value="">— Langsung di bawah Departemen —</option>
                                        {sections
                                            .filter((s) => String(s.department_id) === fDeptId)
                                            .map((s) => (
                                                <option key={s.id} value={s.id}>
                                                    {s.name}
                                                </option>
                                            ))}
                                    </select>
                                </div>
                            )}

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Kode *
                                    </label>
                                    <input
                                        required
                                        type="text"
                                        value={fCode}
                                        onChange={(e) => setFCode(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono uppercase"
                                    />
                                </div>
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Nama *
                                    </label>
                                    <input
                                        required
                                        type="text"
                                        value={fName}
                                        onChange={(e) => setFName(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                    />
                                </div>
                            </div>

                            {modal.kind === 'department' && (
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Departemen Induk (Opsional)
                                    </label>
                                    <select
                                        value={fParentId}
                                        onChange={(e) => setFParentId(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                    >
                                        <option value="">— Tanpa Induk —</option>
                                        {departments
                                            .filter((d) => d.id !== modal.row?.id)
                                            .map((d) => (
                                                <option key={d.id} value={d.id}>
                                                    {d.name} ({d.code})
                                                </option>
                                            ))}
                                    </select>
                                </div>
                            )}

                            {modal.kind === 'position' && (
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label className="block font-medium text-slate-700 mb-1">
                                            Job Family KPI *
                                        </label>
                                        <select
                                            value={fJobFamily}
                                            onChange={(e) => setFJobFamily(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white font-mono"
                                        >
                                            {JOB_FAMILIES.map((jf) => (
                                                <option key={jf} value={jf}>
                                                    {jf}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="block font-medium text-slate-700 mb-1">
                                            Level (1–10)
                                        </label>
                                        <input
                                            type="number"
                                            min={1}
                                            max={10}
                                            value={fLevel}
                                            onChange={(e) => setFLevel(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                        />
                                    </div>
                                </div>
                            )}

                            {modal.kind === 'location' && (
                                <>
                                    <div>
                                        <label className="block font-medium text-slate-700 mb-1">
                                            Kota
                                        </label>
                                        <input
                                            type="text"
                                            value={fCity}
                                            onChange={(e) => setFCity(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium text-slate-700 mb-1">
                                            Alamat
                                        </label>
                                        <textarea
                                            rows={2}
                                            value={fAddress}
                                            onChange={(e) => setFAddress(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                        />
                                    </div>
                                </>
                            )}

                            {modal.kind !== 'location' && (
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Keterangan
                                    </label>
                                    <textarea
                                        rows={2}
                                        value={fDesc}
                                        onChange={(e) => setFDesc(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                    />
                                </div>
                            )}

                            <label className="flex items-center gap-2 text-slate-700">
                                <input
                                    type="checkbox"
                                    checked={fActive}
                                    onChange={(e) => setFActive(e.target.checked)}
                                />
                                <span>Status Aktif</span>
                            </label>

                            <div className="epms-modal-footer">
                                <button
                                    type="button"
                                    onClick={() => setModal(null)}
                                    className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={busy}
                                    className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                                >
                                    {busy ? 'Menyimpan...' : 'Simpan'}
                                </button>
                            </div>
                        </form>
                )}
            </Modal>
        </>
    );
}
