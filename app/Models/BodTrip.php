<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pencatatan Trip Board of Director (BOD).
 *
 * Alur sederhana: BOD dapat langsung berangkat tanpa approval reguler,
 * tanpa penugasan, dan tanpa laporan perjalanan melalui sistem.
 */
class BodTrip extends Model
{
    public const STATUS_SCHEDULED = 'TERJADWAL';

    public const STATUS_DEPARTED = 'BERANGKAT';

    public const STATUS_REPORTED_DONE = 'SELESAI_DILAPORKAN';

    protected $fillable = [
        'recorded_by', 'bod_name', 'bod_user_id', 'departure_date',
        'departure_time', 'notes', 'status', 'status_updated_by',
    ];

    protected $casts = [
        'departure_date' => 'date',
    ];

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function bodUser()
    {
        return $this->belongsTo(User::class, 'bod_user_id');
    }

    public function statusUpdater()
    {
        return $this->belongsTo(User::class, 'status_updated_by');
    }

    /**
     * Label status berbahasa Indonesia.
     *
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_SCHEDULED => 'Terjadwal',
            self::STATUS_DEPARTED => 'Berangkat',
            self::STATUS_REPORTED_DONE => 'Selesai Dilaporkan',
        ];
    }

    public function statusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? $this->status;
    }
}
