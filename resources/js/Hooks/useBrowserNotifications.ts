/**
 * Browser Notification helper.
 *
 * - Meminta izin SEKALI (dari klik tombol pengguna — tidak meminta berulang).
 * - Status langganan disimpan di localStorage per-user.
 * - Menampilkan notifikasi browser hanya ketika tab TIDAK terlihat
 *   (document.hidden) — saat tab terbuka UI menampilkan toast.
 */
import { useCallback, useEffect, useState } from "react";

const STORAGE_KEY = "mmj_browser_notification_enabled";

export function isBrowserNotificationSupported(): boolean {
    return typeof window !== "undefined" && "Notification" in window;
}

export function getPermissionState(): NotificationPermission | "unsupported" {
    if (!isBrowserNotificationSupported()) return "unsupported";
    return Notification.permission;
}

export function isEnabledFor(userId: number | null | undefined): boolean {
    if (!isBrowserNotificationSupported()) return false;
    return (
        localStorage.getItem(`${STORAGE_KEY}:${userId ?? "anon"}`) === "1" &&
        Notification.permission === "granted"
    );
}

export function setEnabledFor(userId: number | null | undefined, enabled: boolean): void {
    localStorage.setItem(`${STORAGE_KEY}:${userId ?? "anon"}`, enabled ? "1" : "0");
}

/** Minta izin (hanya dari interaksi pengguna). Mengembalikan keputusan akhir. */
export async function requestPermission(): Promise<NotificationPermission | "unsupported"> {
    if (!isBrowserNotificationSupported()) return "unsupported";
    if (Notification.permission === "granted") return "granted";
    try {
        return await Notification.requestPermission();
    } catch {
        return Notification.permission;
    }
}

/** Tampilkan browser notification; tidak melakukan apa-apa bila belum diizinkan. */
export function showBrowserNotification(payload: {
    id?: string;
    title: string;
    body: string;
    url?: string | null;
    tag?: string;
}): void {
    if (!isBrowserNotificationSupported() || Notification.permission !== "granted") return;
    if (!document.hidden) return; // tab terlihat -> cukup toast di UI
    try {
        const notification = new Notification(payload.title, {
            body: payload.body,
            tag: payload.tag ?? payload.id ?? "mmj-notification",
            icon: "/favicon.ico",
        });
        notification.onclick = () => {
            window.focus();
            if (payload.url) window.location.href = payload.url;
            notification.close();
        };
    } catch {
        // Beberapa browser (mis. Android Chrome) memerlukan Service Worker;
        // biarkan silent — toast in-app tetap tampil.
    }
}

/**
 * Hook lengkap untuk layout: state izin + toggle + helper.
 */
export function useBrowserNotifications(userId: number | null | undefined) {
    const [permission, setPermission] = useState(getPermissionState());
    const [enabled, setEnabled] = useState(() => isEnabledFor(userId));

    useEffect(() => {
        setPermission(getPermissionState());
        setEnabled(isEnabledFor(userId));
    }, [userId]);

    const enable = useCallback(async (): Promise<boolean> => {
        const result = await requestPermission();
        setPermission(result);
        const granted = result === "granted";
        setEnabledFor(userId, granted);
        setEnabled(granted);
        return granted;
    }, [userId]);

    const disable = useCallback(() => {
        setEnabledFor(userId, false);
        setEnabled(false);
    }, [userId]);

    return { permission, enabled, enable, disable };
}
