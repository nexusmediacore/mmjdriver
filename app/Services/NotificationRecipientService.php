<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Pemetaan penerima notifikasi berdasarkan ROLE (workflow yang sudah ada).
 * Driver HANYA menerima notifikasi penugasannya sendiri (dikirim langsung
 * ke driver terkait, bukan broadcast).
 */
class NotificationRecipientService
{
    /**
     * Kirim Web Push native (browser/perangkat) ke daftar penerima.
     * Dipakai bersama notifikasi database supaya notifikasi muncul
     * via sistem notifikasi browser asli (Chrome/Edge/dst), bukan pop-up web.
     *
     * @param  Collection<int, User>  $recipients
     */
    public static function pushAll($recipients, string $title, string $body, ?string $url = null): void
    {
        $service = app(WebPushNotificationService::class);
        foreach ($recipients as $recipient) {
            $service->notify($recipient, $title, $body, $url);
        }
    }

    /**
     * Superadmin (seluruh request yang membutuhkan persetujuannya).
     *
     * @return Collection<int, User>
     */
    public static function superadmins()
    {
        return User::whereHas('role', fn ($q) => $q->where('name', 'SUPERADMIN'))->get();
    }

    /**
     * Dispatcher (operasional penugasan) — plus Superadmin.
     *
     * @return Collection<int, User>
     */
    public static function dispatchers()
    {
        return User::whereHas('role', fn ($q) => $q->whereIn('name', ['DISPATCHER']))->get();
    }

    /**
     * Dispatcher + Superadmin: notifikasi penolakan / pembatalan yang
     * membutuhkan tindak lanjut operasional.
     *
     * @return Collection<int, User>
     */
    public static function operationsTeam()
    {
        return User::whereHas('role', fn ($q) => $q->whereIn('name', ['SUPERADMIN', 'DISPATCHER']))->get();
    }

    /**
     * Approver departemen (approval perjalanan departemennya).
     *
     * @return Collection<int, User>
     */
    public static function approversOfDepartment(?int $departmentId)
    {
        return User::whereHas('role', fn ($q) => $q->where('name', 'APPROVER'))
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->get();
    }
}
