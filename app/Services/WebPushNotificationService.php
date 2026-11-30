<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Pengiriman Web Push Notification native (Chrome / Edge / Firefox /
 * Safari sesuai dukungan browser masing-masing).
 *
 * Prinsip:
 * - Tidak mengubah status apapun — hanya mengirim notifikasi.
 * - Ke seluruh perangkat AKTIF milik penerima (multi-device).
 * - Endpoint invalid (410/404) otomatis dinonaktifkan / dibersihkan.
 * - Tidak memperlambat proses utama: pengiriman bisa diqueue via afterResponse.
 */
class WebPushNotificationService
{
    protected ?WebPush $client = null;

    protected function client(): WebPush
    {
        if ($this->client === null) {
            $config = config('webpush.minishlink_web_push');
            $vapid = [
                'subject' => config('webpush.vapid.subject'),
                'public_key' => config('webpush.vapid.public_key'),
                'private_key' => config('webpush.vapid.private_key'),
            ];
            // Hanya set VAPID bila key sudah dikonfigurasi; tanpa key,
            // notifikasi hanya terkirim untuk browser yang menerima
            // subscription tanpa VAPID (umumnya tidak — jadi konfigurasi wajib).
            if (! empty($vapid['public_key']) && ! empty($vapid['private_key'])) {
                $vapid['VAPID'] = $vapid;
            }
            unset($vapid['subject'], $vapid['public_key'], $vapid['private_key']);

            $this->client = new WebPush(array_merge($config ?? [], $vapid));
            $this->client->setDefaultOptions(['TTL' => config('webpush.ttl', 3600)]);
        }

        return $this->client;
    }

    /**
     * Sinkron Web Push native ke satu user (judul + isi + url tujuan).
     * Dipanggil tiap event workflow. TIDAK mengubah status apapun.
     *
     * @param  array{title: string, body: string, url?: ?string}  $payload
     */
    public function notify(User $user, string $title, string $body, ?string $url = null): void
    {
        if (! config('webpush.enabled')) {
            return;
        }

        // Hindari double-push untuk event yang sama (tag = hash unik event).
        $this->sendToUser($user, [
            'title' => $title,
            'body' => $body,
            'url' => $url ?? '/',
            'tag' => 'mmj-'.md5($user->id.'|'.$title.'|'.$body),
        ]);
    }

    /**
     * Kirim push native ke SEMUA perangkat aktif milik user.
     *
     * @param  array{title: string, body: string, url?: ?string, tag?: ?string, icon?: ?string}  $payload
     */
    public function sendToUser(User $user, array $payload): void
    {
        $subscriptions = $user->activePushSubscriptions()->get();
        if ($subscriptions->isEmpty()) {
            return;
        }

        $json = json_encode([
            'title' => $payload['title'],
            'body' => $payload['body'],
            'url' => $payload['url'] ?? '/',
            'tag' => $payload['tag'] ?? uniqid('mmj-push-'),
        ], JSON_UNESCAPED_UNICODE);

        $client = $this->client();

        foreach ($subscriptions as $subscription) {
            try {
                $pushSubscription = Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'keys' => array_filter([
                        'p256dh' => $subscription->public_key,
                        'auth' => $subscription->auth_token,
                    ]),
                    'contentEncoding' => $subscription->content_encoding ?: 'aesgcm',
                ]);
                $client->sendNotification($pushSubscription, $json);
                $subscription->forceFill(['last_used_at' => now()])->save();
            } catch (\Throwable $e) {
                Log::warning('WebPush send failed', [
                    'subscription_id' => $subscription->id,
                    'error' => $e->getMessage(),
                ]);
                $this->deactivate($subscription);
            }
        }

        // Flush + tangani response (endpoint expired/invalid -> bersihkan).
        foreach ($client->flush() as $report) {
            if ($report->isSuccess()) {
                continue;
            }
            $endpoint = $report->getEndPoint();
            $expired = $report->isSubscriptionExpired();
            $sub = PushSubscription::where('endpoint', $endpoint)->first();
            if ($sub && $expired) {
                $sub->delete(); // 410 Gone — subscription tidak valid lagi
            } elseif ($sub && ! $report->isSuccess()) {
                $this->deactivate($sub);
            }
        }
    }

    /**
     * Nonaktifkan subscription yang gagal dikirim (bisa diaktifkan ulang
     * oleh user dari pengaturan notifikasi).
     */
    protected function deactivate(PushSubscription $subscription): void
    {
        $subscription->forceFill(['is_active' => false])->save();
    }
}
