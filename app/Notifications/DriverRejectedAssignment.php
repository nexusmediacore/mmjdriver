<?php

namespace App\Notifications;

use App\Models\TripRequest;
use Illuminate\Notifications\Notification;

/**
 * Dikirim ke Admin / SuperAdmin ketika driver menolak penugasan
 * (status DRIVER_REJECTED). Trip tetap tersimpan dan menunggu
 * penggantian driver — tidak perlu membuat Trip Request baru.
 */
class DriverRejectedAssignment extends Notification
{
    public function __construct(
        public TripRequest $trip,
        public ?string $driverName = null,
        public ?string $reason = null,
    ) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return [
            'type' => 'driver_rejected_assignment',
            'trip_id' => $this->trip->id,
            'trip_number' => $this->trip->trip_number,
            'message' => ($this->driverName ?? 'Driver')
                ." menolak penugasan perjalanan {$this->trip->trip_number}. Perlu penggantian driver.",
            'destination' => $this->trip->destination,
            'driver_name' => $this->driverName,
            'reason' => $this->reason,
            'url' => '/trips/'.$this->trip->id,
            'created_at' => now()->toDateTimeString(),
        ];
    }
}
