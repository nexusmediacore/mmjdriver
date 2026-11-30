<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Subscription Web Push (PushSubscription dari Notification API) milik
 * satu user pada satu browser/perangkat. Satu akun boleh punya banyak
 * subscription — setiap browser menyimpan endpoint masing-masing.
 */
class PushSubscription extends Model
{
    protected $fillable = [
        'user_id',
        'endpoint',
        'public_key',
        'auth_token',
        'content_encoding',
        'browser_name',
        'platform',
        'device_name',
        'last_used_at',
        'is_active',
    ];

    protected $casts = [
        'last_used_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Nama tampilan perangkat (untuk daftar perangkat di pengaturan).
     */
    public function displayName(): string
    {
        return trim(($this->browser_name ?: 'Browser').' — '.($this->platform ?: 'Perangkat')
            .($this->device_name ? ' ('.$this->device_name.')' : ''));
    }
}
