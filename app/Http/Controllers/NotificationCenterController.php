<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pusat Notifikasi (halaman riwayat lengkap):
 * semua notifikasi user, filter Semua / Belum Dibaca / Sudah Dibaca.
 */
class NotificationCenterController extends Controller
{
    public function index(Request $request): Response
    {
        $filter = $request->query('filter', 'all');
        $user = $request->user();

        $query = $user->notifications()->orderBy('created_at', 'desc')->limit(100);
        if ($filter === 'unread') {
            $query->whereNull('read_at');
        } elseif ($filter === 'read') {
            $query->whereNotNull('read_at');
        }

        $notifications = $query->get()->map(fn ($n) => [
            'id' => $n->id,
            'type' => $n->type,
            'data' => $n->data,
            'read_at' => $n->read_at,
            'created_at' => $n->created_at->toIso8601String(),
        ])->values()->all();

        return Inertia::render('Notifications/Index', [
            'notifications' => $notifications,
            'unread_count' => $user->unreadNotifications()->count(),
            'filter' => $filter,
        ]);
    }

    public function markRead(Request $request, string $id): RedirectResponse
    {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();
        $notification->markAsRead();

        // Kembali ke halaman asal bila datang dari Notification Center.
        return back();
    }
}
