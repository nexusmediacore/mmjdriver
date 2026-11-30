import { useState } from "react";
import { router } from "@inertiajs/react";
import SectionPage from "@/Components/SectionPage";
import StatCard from "@/Components/UI/StatCard";
import {
    ChartBarIcon,
    CheckCircleIcon,
    XCircleIcon,
    TruckIcon,
    UserGroupIcon,
    ClockIcon,
} from "@heroicons/react/24/outline";
import {
    Chart as ChartJS,
    CategoryScale,
    LinearScale,
    BarElement,
    PointElement,
    LineElement,
    Tooltip,
    Legend,
} from "chart.js";
import { Bar, Line } from "react-chartjs-2";

ChartJS.register(
    CategoryScale,
    LinearScale,
    BarElement,
    PointElement,
    LineElement,
    Tooltip,
    Legend,
);

interface PerformanceRow {
    driver_id: number;
    driver_name: string;
    driver_status: string;
    total_trips: number;
    completed_trips: number;
    cancelled_trips: number;
    rejected_assignments: number;
    running_trips: number;
    present_days: number;
    late_days: number;
    absent_days: number;
    attendance_rate: number | null;
    completion_rate: number;
    acceptance_rate: number | null;
    accepted_assignments: number;
    pending_assignments: number;
    score: number;
}

interface Props {
    period: string;
    from: string | null;
    to: string | null;
    driver_id: number | null;
    periods: Record<string, string>;
    rows: PerformanceRow[];
    trend: Array<{ label: string; completed: number }>;
    summary: {
        total_drivers: number;
        total_trips: number;
        completed_trips: number;
        cancelled_trips: number;
        rejected_assignments: number;
        running_trips: number;
        avg_attendance_rate: number;
        avg_score: number;
    };
    drivers: Array<{ id: number; name: string }>;
}

const PALETTE = [
    "#2563EB",
    "#10B981",
    "#F59E0B",
    "#EF4444",
    "#8B5CF6",
    "#0EA5E9",
    "#6366F1",
    "#EC4899",
    "#14B8A3",
    "#F97316",
];

export default function DriverPerformance({
    period,
    from,
    to,
    driver_id,
    periods,
    rows,
    trend,
    summary,
    drivers,
}: Props) {
    const [selectedPeriod, setSelectedPeriod] = useState(period);
    const [customFrom, setCustomFrom] = useState(from ?? "");
    const [customTo, setCustomTo] = useState(to ?? "");
    const [selectedDriver, setSelectedDriver] = useState(
        driver_id ? String(driver_id) : "",
    );

    const applyFilter = (
        nextPeriod = selectedPeriod,
        nextDriver = selectedDriver,
        nextFrom = customFrom,
        nextTo = customTo,
    ) => {
        router.get(
            route("admin.driver-performance"),
            {
                period: nextPeriod,
                driver_id: nextDriver || undefined,
                from: nextPeriod === "custom" ? nextFrom : undefined,
                to: nextPeriod === "custom" ? nextTo : undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    // Grafik 1: Perbandingan kinerja driver — perjalanan selesai
    const comparisonChart = {
        labels: rows.map((r) => r.driver_name),
        datasets: [
            {
                label: "Perjalanan Selesai",
                data: rows.map((r) => r.completed_trips),
                backgroundColor: PALETTE.map((c) => c + "80"),
                borderColor: PALETTE,
                borderWidth: 1,
            },
        ],
    };

    // Grafik 2: Kehadiran driver — persentase kehadiran
    const attendanceChart = {
        labels: rows.map((r) => r.driver_name),
        datasets: [
            {
                label: "Tingkat Kehadiran (%)",
                data: rows.map((r) => r.attendance_rate ?? 0),
                backgroundColor: "#10B98180",
                borderColor: "#10B981",
                borderWidth: 1,
            },
        ],
    };

    // Grafik 3: Penugasan — diterima / ditolak / selesai
    const assignmentChart = {
        labels: rows.map((r) => r.driver_name),
        datasets: [
            {
                label: "Diterima",
                data: rows.map((r) => r.accepted_assignments),
                backgroundColor: "#2563EB80",
                borderColor: "#2563EB",
                borderWidth: 1,
            },
            {
                label: "Ditolak",
                data: rows.map((r) => r.rejected_assignments),
                backgroundColor: "#EF444480",
                borderColor: "#EF4444",
                borderWidth: 1,
            },
            {
                label: "Selesai",
                data: rows.map((r) => r.completed_trips),
                backgroundColor: "#10B98180",
                borderColor: "#10B981",
                borderWidth: 1,
            },
        ],
    };

    // Grafik 4: Tren kinerja dari waktu ke waktu
    const trendChart = {
        labels: trend.map((t) => t.label),
        datasets: [
            {
                label: "Perjalanan Selesai",
                data: trend.map((t) => t.completed),
                borderColor: "#2563EB",
                backgroundColor: "#2563EB20",
                fill: true,
                tension: 0.3,
                pointRadius: 3,
            },
        ],
    };

    const baseOptions = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { position: "top" as const } },
        scales: {
            y: {
                beginAtZero: true,
                ticks: { color: "#64748B", font: { size: 11 } },
            },
            x: {
                grid: { display: false },
                ticks: { color: "#64748B", font: { size: 11 } },
            },
        },
    };

    const scoreBadge = (score: number) => {
        if (score >= 80) return "bg-green-100 text-green-800";
        if (score >= 60) return "bg-amber-100 text-amber-800";
        return "bg-red-100 text-red-800";
    };

    return (
        <SectionPage
            title="Kinerja Driver"
            eyebrow="Analitik"
            description="Statistik kinerja driver berdasarkan data penugasan, perjalanan, dan absensi aktual."
            actions={
                <div className="flex flex-wrap items-center gap-2">
                    <select
                        value={selectedPeriod}
                        onChange={(e) => {
                            setSelectedPeriod(e.target.value);
                            applyFilter(e.target.value);
                        }}
                        className="rounded-lg border border-[#E2E8F0] bg-white px-3 py-2 text-sm text-[#334155] focus:border-[#2563EB] focus:outline-none"
                    >
                        {Object.entries(periods).map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                    {selectedPeriod === "custom" && (
                        <>
                            <input
                                type="date"
                                value={customFrom}
                                onChange={(e) => setCustomFrom(e.target.value)}
                                className="rounded-lg border border-[#E2E8F0] px-3 py-2 text-sm"
                            />
                            <input
                                type="date"
                                value={customTo}
                                onChange={(e) => setCustomTo(e.target.value)}
                                className="rounded-lg border border-[#E2E8F0] px-3 py-2 text-sm"
                            />
                            <button
                                type="button"
                                onClick={() => applyFilter()}
                                className="rounded-lg bg-[#2563EB] px-3 py-2 text-sm font-medium text-white hover:bg-[#1D4ED8]"
                            >
                                Terapkan
                            </button>
                        </>
                    )}
                    <select
                        value={selectedDriver}
                        onChange={(e) => {
                            setSelectedDriver(e.target.value);
                            applyFilter(selectedPeriod, e.target.value);
                        }}
                        className="rounded-lg border border-[#E2E8F0] bg-white px-3 py-2 text-sm text-[#334155] focus:border-[#2563EB] focus:outline-none"
                    >
                        <option value="">Semua Driver</option>
                        {drivers.map((d) => (
                            <option key={d.id} value={d.id}>
                                {d.name}
                            </option>
                        ))}
                    </select>
                </div>
            }
        >
            <div className="mb-6 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
                <StatCard
                    tone="blue"
                    title="Total Perjalanan"
                    value={summary.total_trips}
                    icon={<TruckIcon className="h-5 w-5" />}
                />
                <StatCard
                    tone="green"
                    title="Selesai"
                    value={summary.completed_trips}
                    icon={<CheckCircleIcon className="h-5 w-5" />}
                />
                <StatCard
                    tone="slate"
                    title="Dibatalkan"
                    value={summary.cancelled_trips}
                    icon={<XCircleIcon className="h-5 w-5" />}
                />
                <StatCard
                    tone="amber"
                    title="Ditolak Driver"
                    value={summary.rejected_assignments}
                    icon={<XCircleIcon className="h-5 w-5" />}
                />
                <StatCard
                    tone="purple"
                    title="Berlangsung"
                    value={summary.running_trips}
                    icon={<ClockIcon className="h-5 w-5" />}
                />
                <StatCard
                    tone="sky"
                    title="Skor Rata-rata"
                    value={summary.avg_score}
                    icon={<ChartBarIcon className="h-5 w-5" />}
                />
            </div>

            {rows.length === 0 ? (
                <div className="rounded-xl border border-[#E2E8F0] bg-white p-12 text-center text-sm text-[#94A3B8]">
                    Belum ada data kinerja pada periode ini.
                </div>
            ) : (
                <>
                    <div className="mb-6 grid grid-cols-1 gap-5 lg:grid-cols-2">
                        <Panel
                            title="Perbandingan Kinerja Driver"
                            description="Total perjalanan selesai setiap driver"
                            icon={<ChartBarIcon className="h-4 w-4" />}
                        >
                            <div className="h-64">
                                <Bar
                                    options={baseOptions}
                                    data={comparisonChart}
                                />
                            </div>
                        </Panel>
                        <Panel
                            title="Kehadiran Driver"
                            description="Tingkat kehadiran per driver (%)"
                            icon={<UserGroupIcon className="h-4 w-4" />}
                        >
                            <div className="h-64">
                                <Bar
                                    options={baseOptions}
                                    data={attendanceChart}
                                />
                            </div>
                        </Panel>
                        <Panel
                            title="Penugasan Driver"
                            description="Penugasan diterima / ditolak / selesai"
                            icon={<TruckIcon className="h-4 w-4" />}
                        >
                            <div className="h-64">
                                <Bar
                                    options={baseOptions}
                                    data={assignmentChart}
                                />
                            </div>
                        </Panel>
                        <Panel
                            title="Tren Kinerja"
                            description="Perkembangan perjalanan selesai dari waktu ke waktu"
                            icon={<ChartBarIcon className="h-4 w-4" />}
                        >
                            <div className="h-64">
                                <Line options={baseOptions} data={trendChart} />
                            </div>
                        </Panel>
                    </div>

                    <div className="overflow-x-auto rounded-xl border border-[#E2E8F0] bg-white">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b-2 border-[#E2E8F0] bg-[#F8FAFC] text-left text-xs uppercase tracking-wide text-[#64748B]">
                                    <th className="px-4 py-3 font-semibold">
                                        No.
                                    </th>
                                    <th className="px-4 py-3 font-semibold">
                                        Driver
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Ditugaskan
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Selesai
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Dibatalkan
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Ditolak
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Berlangsung
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Hadir
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Tidak Hadir
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Kehadiran
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Penyelesaian
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Penerimaan
                                    </th>
                                    <th className="px-4 py-3 text-center font-semibold">
                                        Skor
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r, i) => (
                                    <tr
                                        key={r.driver_id}
                                        className="border-b border-[#F1F5F9] hover:bg-[#F8FAFC]"
                                    >
                                        <td className="px-4 py-3 text-center">
                                            {i + 1}
                                        </td>
                                        <td className="px-4 py-3 font-medium text-[#0F172A]">
                                            {r.driver_name}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {r.total_trips}
                                        </td>
                                        <td className="px-4 py-3 text-center text-green-700">
                                            {r.completed_trips}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {r.cancelled_trips}
                                        </td>
                                        <td className="px-4 py-3 text-center text-red-600">
                                            {r.rejected_assignments}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {r.running_trips}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {r.present_days}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {r.absent_days}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {r.attendance_rate !== null
                                                ? `${r.attendance_rate}%`
                                                : "-"}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {r.completion_rate}%
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {r.acceptance_rate !== null
                                                ? `${r.acceptance_rate}%`
                                                : "-"}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            <span
                                                className={`rounded px-2 py-0.5 text-xs font-semibold ${scoreBadge(r.score)}`}
                                            >
                                                {r.score}
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </>
            )}
        </SectionPage>
    );
}

function Panel({
    title,
    description,
    icon,
    children,
}: {
    title: string;
    description: string;
    icon: React.ReactNode;
    children: React.ReactNode;
}) {
    return (
        <div className="rounded-xl border border-[#E2E8F0] bg-white p-5 shadow-sm">
            <div className="mb-3 flex items-center gap-2">
                <span className="text-[#2563EB]">{icon}</span>
                <div>
                    <h3 className="text-sm font-semibold text-[#0F172A]">
                        {title}
                    </h3>
                    <p className="text-xs text-[#64748B]">{description}</p>
                </div>
            </div>
            {children}
        </div>
    );
}
