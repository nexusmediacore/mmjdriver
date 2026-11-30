<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pengelolaan Web Push subscription per browser/perangkat.
 *
 * - POST subscribe   : simpan PushSubscription dari Notification API.
 * - POST unsubscribe : nonaktifkan subscription perangkat tertentu (atau endpoint saat ini).
 * - GET  devices     : daftar perangkat/browser yang punya notifikasi aktif.
 * - GET  vapid-key   : public key VAPID untuk frontend.
 */
class PushSubscriptionController extends Controller
{
    public function vapidKey(): JsonResponse
    {
        return response()->json([
            'public_key' => config('webpush.vapid.public_key'),
        ]);
    }

    public function devices(Request $request): JsonResponse
    {
        $devices = $request->user()->pushSubscriptions()
            ->orderByDesc('last_used_at')
            ->get()
            ->map(fn (PushSubscription $s) => [
                'id' => $s->id,
                'display_name' => $s->displayName(),
                'is_active' => $s->is_active,
                'last_used_at' => $s->last_used_at?->toIso8601String(),
                'endpoint_tail' => substr($s->endpoint, -12),
            ])->values();

        return response()->json(['devices' => $devices]);
    }

    /**
     * Simpan subscription browser. Endpoint unik — upsert, lalu aktifkan
     * kembali bila sebelumnya dinonaktifkan.
     */
    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'url', 'max:500'],
            'keys.p256dh' => ['required', 'string'],
            'keys.auth' => ['required', 'string'],
            'content_encoding' => ['nullable', 'string', 'max:50'],
            'browser_name' => ['nullable', 'string', 'max:50'],
            'platform' => ['nullable', 'string', 'max:50'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $subscription = PushSubscription::updateOrCreate(
            ['endpoint' => $data['endpoint']],
            [
                'user_id' => $request->user()->id,
                'public_key' => $data['keys']['p256dh'],
                'auth_token' => $data['keys']['auth'],
                'content_encoding' => $data['content_encoding'] ?? 'aes128gcm',
                'browser_name' => $data['browser_name'] ?? null,
                'platform' => $data['platform'] ?? null,
                'device_name' => $data['device_name'] ?? null,
                'is_active' => true,
                'last_used_at' => now(),
            ],
        );

        return response()->json([
            'ok' => true,
            'id' => $subscription->id,
            'display_name' => $subscription->displayName(),
        ]);
    }

    /**
     * Nonaktifkan subscription: milik user sendiri saja.
     * Tanpa id => nonaktifkan endpoint perangkat ini (dari toggle UI).
     */
    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['nullable', 'integer', Rule::exists('push_subscriptions', 'id')],
            'endpoint' => ['nullable', 'string', 'url', 'max:500'],
        ]);

        if (! empty($data['id'])) {
            $request->user()->pushSubscriptions()->whereKey($data['id'])->firstOrFail()
                ->forceFill(['is_active' => false])->save();
        } elseif (! empty($data['endpoint'])) {
            $request->user()->pushSubscriptions()
                ->where('endpoint', $data['endpoint'])
                ->firstOrFail()
                ->forceFill(['is_active' => false])->save();
        } else {
            return response()->json(['ok' => false, 'message' => 'id atau endpoint wajib.'], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'integer']]);
        $request->user()->pushSubscriptions()->whereKey($data['id'])->firstOrFail()
            ->forceFill(['is_active' => true])->save();

        return response()->json(['ok' => true]);
    }
}
