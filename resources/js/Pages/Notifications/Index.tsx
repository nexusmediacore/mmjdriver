import { useState } from "react";
import { router } from "@inertiajs/react";
import SectionPage from "@/Components/SectionPage";

interface NotificationItem {
    id: string;
    type: string;
    data: Record<string, unknown>;
    read_at: string | null;
    created_at: string;
}

const TYPE_LABELS: Record<string, string> = {
    "App\\Notifications\\TripCreatedNotification": "Permintaan Perjalanan Baru",
    "App\\Notifications\\TripSubmitted": "Trip Diajukan",
    "App\\Notifications\\TripApproved": "Trip Disetujui",
    "App\\Notifications\\TripRejected": "Trip Ditolak",
    "App\\Notifications\\DriverAssigned": "Driver Ditugaskan",
    "App\\Notifications\\DriverAssignedNotification": "Driver Ditugaskan",
    "App\\Notifications\\DriverRejectedAssignment": "Driver Menolak Penugasan",
    "App\\Notifications\\TripCompletionRequested": "Pengajuan Selesai",
    "App\\Notifications\\TripCompletionApproved": "Penyelesaian Disetujui",
    "App\\Notifications\\LoadingApprovalRequested":
        "Persetujuan Driver Bantu Muat",
    "App\\Notifications\\LoadingApprovalDecision":
        "Keputusan Driver Bantu Muat",
};

function timeAgo(iso: string): string {
    const diff = Date.now() - new Date(iso).getTime();
    const mins = Math.floor(diff / 60000);
    if (mins < 1) return "baru saja";
    if (mins < 60) return `${mins} menit lalu`;
    const hours = Math.floor(mins / 60);
    if (hours < 24) return `${hours} jam lalu`;
    return `${Math.floor(hours / 24)} hari lalu`;
}

export default function NotificationCenter({
    notifications,
    unread_count,
    filter: initialFilter,
}: {
    notifications: NotificationItem[];
    unread_count: number;
    filter: string;
}) {
    const [filter, setFilter] = useState(initialFilter);

    const applyFilter = (next: string) => {
        setFilter(next);
        router.get(
            route("notifications.index"),
            { filter: next },
            { preserveState: true, preserveScroll: true },
        );
    };

    const openNotification = (n: NotificationItem) => {
        if (n.read_at === null) {
            router.post(
                route("notifications.read", n.id),
                {},
                { preserveScroll: true },
            );
        }
        const url = typeof n.data?.url === "string" ? n.data.url : null;
        if (url) router.visit(url);
    };

    const markAllRead = () => {
        router.post(
            route("notifications.read-all"),
            {},
            { preserveScroll: true },
        );
    };

    return (
        <SectionPage
            title="Pusat Notifikasi"
            eyebrow="Riwayat"
            description={`Riwayat notifikasi Anda — ${unread_count} belum dibaca.`}
            actions={
                unread_count > 0 ? (
                    <button
                        type="button"
                        onClick={markAllRead}
                        className="rounded-lg bg-[#2563EB] px-4 py-2 text-sm font-semibold text-white hover:bg-[#1D4ED8]"
                    >
                        Tandai Semua Dibaca
                    </button>
                ) : undefined
            }
        >
            <div className="mb-4 flex gap-2">
                {(
                    [
                        ["all", "Semua"],
                        ["unread", "Belum Dibaca"],
                        ["read", "Sudah Dibaca"],
                    ] as Array<[string, string]>
                ).map(([value, label]) => (
                    <button
                        key={value}
                        type="button"
                        onClick={() => applyFilter(value)}
                        className={`rounded-lg border px-3 py-1.5 text-xs font-semibold transition ${
                            filter === value
                                ? "border-[#2563EB] bg-[#2563EB] text-white"
                                : "border-[#E2E8F0] bg-white text-[#64748B] hover:bg-[#F1F5F9]"
                        }`}
                    >
                        {label}
                    </button>
                ))}
            </div>

            <div className="overflow-hidden rounded-xl border border-[#E2E8F0] bg-white">
                {notifications.length === 0 ? (
                    <p className="px-4 py-12 text-center text-sm text-[#94A3B8]">
                        Belum ada notifikasi pada filter ini.
                    </p>
                ) : (
                    <ul className="divide-y divide-[#E2E8F0]">
                        {notifications.map((n) => (
                            <li key={n.id}>
                                <button
                                    type="button"
                                    onClick={() => openNotification(n)}
                                    className={`flex w-full items-start gap-3 px-5 py-4 text-left transition hover:bg-[#F8FAFC] ${
                                        n.read_at === null
                                            ? "bg-[#EFF6FF]"
                                            : "bg-white"
                                    }`}
                                >
                                    <span
                                        className={`mt-1.5 h-2 w-2 flex-shrink-0 rounded-full ${
                                            n.read_at === null
                                                ? "bg-[#2563EB]"
                                                : "bg-[#CBD5E1]"
                                        }`}
                                    />
                                    <span className="min-w-0 flex-1">
                                        <span className="block text-sm font-semibold text-[#0F172A]">
                                            {TYPE_LABELS[n.type] ??
                                                "Notifikasi"}
                                        </span>
                                        <span className="mt-0.5 block text-sm text-[#475569]">
                                            {String(n.data?.message ?? "")}
                                        </span>
                                        <span className="mt-1 block text-xs text-[#94A3B8]">
                                            {timeAgo(n.created_at)} •{" "}
                                            {n.read_at === null
                                                ? "Belum dibaca"
                                                : "Sudah dibaca"}
                                        </span>
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </SectionPage>
    );
}
