import { router, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import {
    getPermissionState,
    showBrowserNotification,
    useBrowserNotifications,
} from "@/Hooks/useBrowserNotifications";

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

type Filter = "all" | "unread" | "read";

function timeAgo(iso: string): string {
    const diff = Date.now() - new Date(iso).getTime();
    const mins = Math.floor(diff / 60000);
    if (mins < 1) return "baru saja";
    if (mins < 60) return `${mins} menit lalu`;
    const hours = Math.floor(mins / 60);
    if (hours < 24) return `${hours} jam lalu`;
    const days = Math.floor(hours / 24);
    return `${days} hari lalu`;
}

export default function NotificationBell() {
    const page = usePage() as unknown as {
        props: {
            auth: {
                user: { id: number; role?: { name: string } | null } | null;
            };
            unreadNotifications: NotificationItem[];
            unreadNotificationsCount: number;
        };
    };
    const notifications = page.props.unreadNotifications ?? [];
    const unreadCount = page.props.unreadNotificationsCount ?? 0;
    const userId = page.props.auth?.user?.id ?? null;
    const { permission, enabled, enable, disable } =
        useBrowserNotifications(userId);

    const skipRefresh = useRef(false);
    const [open, setOpen] = useState(false);
    const [filter, setFilter] = useState<Filter>("all");
    const [toast, setToast] = useState<NotificationItem | null>(null);
    // ID notifikasi yang sudah ditampilkan sebagai toast/browser notification
    // agar event yang sama tidak muncul berulang (anti-duplikat antar-tab).
    const seenIds = useRef<Set<string>>(new Set());
    const initialized = useRef(false);

    // Polling ringan: muat ulang prop notifikasi setiap 30 detik tanpa
    // reload halaman (partial reload, hanya prop notifikasi).
    useEffect(() => {
        const interval = setInterval(() => {
            router.reload({
                only: ["unreadNotifications", "unreadNotificationsCount"],
            });
        }, 30000);
        return () => clearInterval(interval);
    }, []);

    // Toast in-app + browser notification untuk notifikasi BARU.
    useEffect(() => {
        const fresh = notifications.filter(
            (n) => !initialized.current || !seenIds.current.has(n.id),
        );
        initialized.current = true;
        if (fresh.length === 0) return;
        // Tandai semua sudah terlihat; toast hanya untuk yang belum pernah
        // muncul di tab ini (mencegah notifikasi ganda antar beberapa tab).
        fresh.forEach((n) => seenIds.current.add(n.id));
        const latest = fresh[0];
        setToast(latest);
        showBrowserNotification({
            id: latest.id,
            title: TYPE_LABELS[latest.type] ?? "Notifikasi",
            body: String(latest.data?.message ?? ""),
            url: typeof latest.data?.url === "string" ? latest.data.url : null,
        });
        const timer = setTimeout(() => setToast(null), 8000);
        return () => clearTimeout(timer);
    }, [notifications]);

    const refresh = () => {
        if (skipRefresh.current) {
            skipRefresh.current = false;
            return;
        }
        router.reload({
            only: ["unreadNotifications", "unreadNotificationsCount"],
        });
    };

    const markRead = (id: string) => {
        router.post(
            route("notifications.read", id),
            {},
            { preserveScroll: true },
        );
    };

    const markAllRead = () => {
        router.post(
            route("notifications.read-all"),
            {},
            { preserveScroll: true },
        );
    };

    const openNotification = (n: NotificationItem) => {
        const url = typeof n.data?.url === "string" ? n.data.url : null;
        if (n.read_at === null) {
            markRead(n.id);
        }
        if (url) {
            router.visit(url, { preserveScroll: false });
        }
        setOpen(false);
    };

    const visible = notifications.filter((n) => {
        if (filter === "unread") return n.read_at === null;
        if (filter === "read") return n.read_at !== null;
        return true;
    });

    return (
        <div className="relative">
            <button
                type="button"
                onClick={() => {
                    setOpen((p) => !p);
                    refresh();
                }}
                className="relative flex h-9 w-9 items-center justify-center rounded-full border border-[#E2E8F0] bg-white text-[#64748B] transition hover:border-[#BFDBFE] hover:text-[#2563EB]"
                aria-label="Notifikasi"
            >
                <svg
                    className="h-5 w-5"
                    fill="none"
                    viewBox="0 0 24 24"
                    strokeWidth={1.8}
                    stroke="currentColor"
                >
                    <path
                        strokeLinecap="round"
                        strokeLinejoin="round"
                        d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0"
                    />
                </svg>
                {unreadCount > 0 && (
                    <span className="absolute -right-1 -top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-[#DC2626] px-1 text-[0.65rem] font-bold text-white">
                        {unreadCount > 99 ? "99+" : unreadCount}
                    </span>
                )}
            </button>

            {open && (
                <>
                    <div
                        className="fixed inset-0 z-40"
                        onClick={() => setOpen(false)}
                    />
                    <div
                        className="absolute right-0 z-50 mt-2 w-80 overflow-hidden rounded-lg border-2 border-[#0F172A] bg-white shadow-[0_20px_50px_-12px_rgba(15,23,42,0.45)]"
                        role="menu"
                    >
                        <div className="flex items-center justify-between border-b-2 border-[#E2E8F0] bg-[#0F172A] px-4 py-3">
                            <span className="text-sm font-bold text-white">
                                Notifikasi
                            </span>
                            {unreadCount > 0 && (
                                <button
                                    type="button"
                                    onClick={markAllRead}
                                    className="text-xs font-semibold text-[#93C5FD] hover:underline"
                                >
                                    Tandai semua dibaca
                                </button>
                            )}
                        </div>

                        {/* Filter: Semua / Belum Dibaca / Sudah Dibaca */}
                        <div className="flex gap-1 border-b border-[#E2E8F0] bg-white px-3 py-2">
                            {(
                                [
                                    ["all", "Semua"],
                                    ["unread", "Belum Dibaca"],
                                    ["read", "Sudah Dibaca"],
                                ] as Array<[Filter, string]>
                            ).map(([value, label]) => (
                                <button
                                    key={value}
                                    type="button"
                                    onClick={() => setFilter(value)}
                                    className={`rounded px-2 py-1 text-[0.7rem] font-semibold transition ${
                                        filter === value
                                            ? "bg-[#2563EB] text-white"
                                            : "text-[#64748B] hover:bg-[#F1F5F9]"
                                    }`}
                                >
                                    {label}
                                </button>
                            ))}
                        </div>

                        {/* Pengaturan notifikasi browser */}
                        <div className="flex items-center justify-between gap-2 border-b border-[#E2E8F0] bg-[#F8FAFC] px-3 py-2">
                            <span className="text-[0.7rem] text-[#475569]">
                                Notifikasi Browser{" "}
                                {permission === "unsupported"
                                    ? "(tidak didukung)"
                                    : permission === "denied"
                                      ? "(diblokir)"
                                      : ""}
                            </span>
                            {enabled ? (
                                <button
                                    type="button"
                                    onClick={disable}
                                    className="rounded border border-[#E2E8F0] bg-white px-2 py-0.5 text-[0.7rem] font-semibold text-[#64748B] hover:text-[#DC2626]"
                                >
                                    Nonaktifkan
                                </button>
                            ) : (
                                <button
                                    type="button"
                                    onClick={async () => {
                                        const granted = await enable();
                                        if (granted)
                                            router.reload({
                                                only: ["unreadNotifications"],
                                            });
                                    }}
                                    className="rounded bg-[#2563EB] px-2 py-0.5 text-[0.7rem] font-semibold text-white hover:bg-[#1D4ED8]"
                                >
                                    Aktifkan
                                </button>
                            )}
                        </div>

                        <div className="max-h-80 overflow-y-auto bg-white">
                            {visible.length === 0 ? (
                                <p className="px-4 py-6 text-center text-sm text-[#64748B]">
                                    {filter === "all"
                                        ? "Tidak ada notifikasi."
                                        : "Tidak ada notifikasi pada filter ini."}
                                </p>
                            ) : (
                                visible.map((n) => (
                                    <button
                                        key={n.id}
                                        type="button"
                                        onClick={() => openNotification(n)}
                                        className={`flex w-full items-start gap-3 border-b border-[#E2E8F0] px-4 py-3 text-left transition ${
                                            n.read_at === null
                                                ? "bg-[#EFF6FF]"
                                                : "bg-white hover:bg-[#F8FAFC]"
                                        }`}
                                    >
                                        <span
                                            className={`mt-1 h-2 w-2 flex-shrink-0 rounded-full ${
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
                                            <span className="mt-0.5 block truncate text-xs text-[#475569]">
                                                {String(n.data?.message ?? "")}
                                            </span>
                                            <span className="mt-0.5 block text-[0.7rem] text-[#94A3B8]">
                                                {timeAgo(n.created_at)}
                                            </span>
                                        </span>
                                    </button>
                                ))
                            )}
                        </div>
                        <div className="border-t-2 border-[#E2E8F0] bg-[#F8FAFC] px-4 py-2.5 text-center">
                            <button
                                type="button"
                                onClick={() => {
                                    router.visit("/notifications", {
                                        preserveScroll: false,
                                    });
                                    setOpen(false);
                                }}
                                className="text-xs font-semibold text-[#2563EB] hover:underline"
                            >
                                Lihat Semua Notifikasi
                            </button>
                        </div>
                    </div>
                </>
            )}

            {/* Toast in-app ketika tab sedang terbuka */}
            {toast && (
                <button
                    type="button"
                    onClick={() => {
                        openNotification(toast);
                        setToast(null);
                    }}
                    className="fixed bottom-5 right-5 z-[60] w-80 animate-[mmj-toast-in_0.25s_ease-out] rounded-xl border-l-4 border-[#2563EB] bg-white p-4 text-left shadow-[0_10px_40px_-10px_rgba(15,23,42,0.4)]"
                >
                    <p className="text-xs font-bold uppercase tracking-wide text-[#2563EB]">
                        {TYPE_LABELS[toast.type] ?? "Notifikasi"}
                    </p>
                    <p className="mt-1 line-clamp-2 text-sm text-[#0F172A]">
                        {String(toast.data?.message ?? "")}
                    </p>
                    <p className="mt-1 text-[0.7rem] text-[#94A3B8]">
                        {timeAgo(toast.created_at)} — klik untuk membuka
                    </p>
                </button>
            )}
        </div>
    );
}
