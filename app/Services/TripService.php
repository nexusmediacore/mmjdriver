<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Driver;
use App\Models\LoadingRequest;
use App\Models\TripAssignment;
use App\Models\TripRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\DriverAssigned;
use App\Notifications\DriverRejectedAssignment;
use App\Notifications\TripApproved;
use App\Notifications\TripCompletionApproved;
use App\Notifications\TripCreatedNotification;
use App\Notifications\TripRejected;
use App\Notifications\TripSubmitted;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TripService
{
    public function generateTripNumber(): string
    {
        $year = now()->year;

        // Nomor trip selalu memakai format bertahun: TRIP-<tahun>-<urutan>.
        // Urutan direset per tahun sehingga tiap tahun mulai dari 0001.
        $prefix = "TRIP-{$year}-";

        // Cari urutan tertinggi untuk tahun berjalan. Termasuk soft-deleted
        // karena unique index tetap berlaku pada record terhapus.
        // Perhitungan dilakukan di PHP agar berjalan di MySQL maupun SQLite.
        $maxSeq = TripRequest::withTrashed()
            ->where('trip_number', 'like', "TRIP-{$year}-%")
            ->pluck('trip_number')
            ->map(function ($number) {
                return preg_match('/(\d+)$/', (string) $number, $m) ? (int) $m[1] : 0;
            })
            ->max() ?? 0;

        // Jaga-jaga: geser nomor hingga benar-benar unik
        $nextSeq = max(1, $maxSeq + 1);
        do {
            $candidate = $prefix.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
            $exists = TripRequest::withTrashed()
                ->where('trip_number', $candidate)
                ->exists();
            if ($exists) {
                $nextSeq++;

                continue;
            }

            return $candidate;
        } while (true);
    }

    public function createTrip(array $data, $user): TripRequest
    {
        return DB::transaction(function () use ($data, $user) {
            // Hanya SuperAdmin yang dapat menentukan prioritas saat mengajukan.
            // Peran lain (admin departemen, karyawan) hanya dapat mengusulkan
            // prioritas lewat `requested_priority` + `urgency_notes`.
            $isSuperAdmin = $user->role?->name === 'SUPERADMIN';
            $isDriver = $user->role?->name === 'DRIVER';
            $finalPriority = $isSuperAdmin
                ? ($data['priority'] ?? TripRequest::PRIORITY_NORMAL)
                : TripRequest::PRIORITY_NORMAL;

            $departmentId = ($isSuperAdmin || $isDriver) ? $data['department_id'] : $user->department_id;

            // Trip dari departemen BOD (Board of Directors) otomatis disetujui:
            // tidak perlu submit maupun approval, langsung masuk alur penugasan driver.
            $isBodTrip = Department::isBod((int) $departmentId);

            if ($isBodTrip) {
                // BOD tidak mengisi informasi perjalanan. Isi nilai default
                // agar trip tetap valid dan siap dijadwalkan dispatcher.
                $data = array_merge($data, [
                    'destination' => $data['destination'] ?? 'Menunggu konfirmasi BOD',
                    'purpose' => $data['purpose'] ?? 'Perjalanan Board of Directors',
                    'departure_time' => $data['departure_time'] ?? now()->addDay()->setHour(8)->setMinute(0)->setSecond(0),
                    'passenger_count' => $data['passenger_count'] ?? 1,
                ]);
            }

            $trip = TripRequest::create([
                'trip_number' => $this->generateTripNumber(),
                'bod_link' => $data['bod_link'] ?? null,
                'requestor_id' => $user->id,
                'department_id' => $departmentId,
                'request_type' => $data['request_type'] ?? TripRequest::TYPE_BUSINESS_TRIP,
                'trip_date' => $data['trip_date'] ?? ($isBodTrip
                    ? now()->addDay()->toDateString()
                    : now()->toDateString()),
                'departure_time' => $data['departure_time'] ?? null,
                'estimated_return_time' => $data['estimated_return_time'] ?? null,
                'destination' => $data['destination'],
                'destination_address' => $data['destination_address'] ?? null,
                'guest_pickup_location' => $data['guest_pickup_location'] ?? null,
                'guest_institution' => $data['guest_institution'] ?? null,
                'cargo_pickup_location' => $data['cargo_pickup_location'] ?? null,
                'cargo_description' => $data['cargo_description'] ?? null,
                'purpose' => $data['purpose'] ?? null,
                'passenger_count' => $data['passenger_count'] ?? 1,
                'priority' => $finalPriority,
                'requested_priority' => $data['requested_priority'] ?? null,
                'urgency_notes' => $data['urgency_notes'] ?? null,
                'requires_loading_assistance' => $this->isPurchasingLoadingTrip($data, $departmentId)
                    ? true
                    : ($data['requires_loading_assistance'] ?? false),
                'notes' => $data['notes'] ?? null,
                'status' => $isBodTrip ? TripRequest::STATUS_APPROVED : TripRequest::STATUS_DRAFT,
                'created_by' => $user->id,
                'updated_by' => $user->id,
                'approved_by' => $isBodTrip ? $user->id : null,
                'approved_at' => $isBodTrip ? now() : null,
                'approval_notes' => $isBodTrip ? 'Otomatis disetujui (departemen BOD).' : null,
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'CREATE_TRIP',
                'module' => 'TripRequest',
                'record_type' => 'TripRequest',
                'record_id' => $trip->id,
                'new_value' => json_encode([
                    'trip_number' => $trip->trip_number,
                    'status' => $trip->status,
                    'destination' => $trip->destination,
                    'request_type' => $trip->request_type,
                ]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            if ($isBodTrip) {
                // Catat auto-approval agar jejak audit tetap utuh, lalu lewati
                // seluruh alur submit/waiting-approval.
                AuditLog::create([
                    'user_id' => $user->id,
                    'action' => 'AUTO_APPROVE_TRIP',
                    'module' => 'TripRequest',
                    'record_type' => 'TripRequest',
                    'record_id' => $trip->id,
                    'new_value' => json_encode([
                        'status' => TripRequest::STATUS_APPROVED,
                        'reason' => 'Departemen BOD otomatis disetujui.',
                    ]),
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);

                $trip->statusLogs()->create([
                    'from_status' => null,
                    'to_status' => TripRequest::STATUS_APPROVED,
                    'changed_by' => $user->id,
                    'notes' => 'Otomatis disetujui (departemen BOD).',
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);

                return $trip;
            }

            // Notifikasi ke superadmin saat trip dibuat dari departemen
            $this->notifySuperadminOnTripCreation($trip);

            if (isset($data['passengers']) && count($data['passengers']) > 0) {
                foreach ($data['passengers'] as $passengerData) {
                    $trip->passengers()->create($passengerData);
                }
            }

            // Driver pendukung loading dipilih langsung saat membuat trip
            // request (bisa lebih dari satu). Semua driver pendukung berstatus
            // STANDBY dan bersedia membantu loading (sudah divalidasi di
            // StoreTripRequest). Trip masih DRAFT — assignment pendukung
            // dibuat sekarang agar dispatcher tidak perlu menugaskan ulang.
            // Muat barang: pemohon bisa memilih supir siapa saja yang ikut
            // muat (tanpa batasan status). Penugasan dibuat langsung saat
            // permintaan disimpan — trip tidak masuk status WAITING_DRIVER.
            $supportDriverIds = collect($data['loading_support_driver_ids'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique()
                ->values();

            if ($supportDriverIds->isNotEmpty()) {
                $this->assignLoadingSupportDrivers($trip, $supportDriverIds->all(), $user);

                // Pemilihan driver bantu muat menunggu persetujuan Superadmin.
                app(LoadingApprovalService::class)->requestApproval($trip->fresh());
            }

            return $trip;
        });
    }

    /**
     * Catat driver pendukung loading pada trip yang baru dibuat.
     *
     * @param  array<int, int>  $driverIds
     */
    protected function assignLoadingSupportDrivers(TripRequest $trip, array $driverIds, $user): void
    {
        // Mode muat barang: bebas pilih driver apa pun — tanpa filter status
        // maupun kesediaan loading. Driver apa pun boleh ditunjuk.
        $drivers = Driver::whereIn('id', $driverIds)->get();

        foreach ($drivers as $driver) {
            $trip->assignments()->create([
                'driver_id' => $driver->id,
                'vehicle_id' => null,
                'role' => TripAssignment::ROLE_LOADING_SUPPORT,
                'assigned_by' => $user->id,
                'assigned_at' => now(),
                'driver_response' => TripAssignment::RESPONSE_PENDING,
            ]);

            $trip->loadingRequests()->create([
                'driver_id' => $driver->id,
                'status' => LoadingRequest::STATUS_PENDING,
                'approval_status' => LoadingRequest::APPROVAL_PENDING,
                'notes' => 'Driver bantu muat (dipilih saat membuat trip request)',
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'ASSIGN_LOADING_SUPPORT',
                'module' => 'TripRequest',
                'record_type' => 'TripRequest',
                'record_id' => $trip->id,
                'new_value' => json_encode(['driver_id' => $driver->id, 'via' => 'trip_request']),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
        }
    }

    /**
     * Perbarui permintaan perjalanan.
     * SuperAdmin dapat mengedit semua field dalam status apa pun
     * (termasuk COMPLETED); non-SuperAdmin hanya DRAFT.
     */
    public function updateTrip(TripRequest $trip, array $data, $user, bool $isSuperAdmin = false): TripRequest
    {
        if (! $isSuperAdmin && $trip->status !== TripRequest::STATUS_DRAFT) {
            throw new \Exception('Hanya permintaan berstatus Draft yang dapat diedit.');
        }

        return DB::transaction(function () use ($trip, $data, $user, $isSuperAdmin) {
            $trip->update([
                'request_type' => $isSuperAdmin && array_key_exists('request_type', $data)
                    ? ($data['request_type'] ?? $trip->request_type)
                    : $trip->request_type,
                'department_id' => $isSuperAdmin
                    ? ($data['department_id'] ?? $trip->department_id)
                    : $trip->department_id,
                'trip_date' => $isSuperAdmin && array_key_exists('trip_date', $data)
                    ? ($data['trip_date'] ?? $trip->trip_date)
                    : $trip->trip_date,
                'departure_time' => $isSuperAdmin && array_key_exists('departure_time', $data)
                    ? $data['departure_time']
                    : $trip->departure_time,
                'estimated_return_time' => $isSuperAdmin && array_key_exists('estimated_return_time', $data)
                    ? ($data['estimated_return_time'] ?? $trip->estimated_return_time)
                    : $trip->estimated_return_time,
                'destination' => $isSuperAdmin && array_key_exists('destination', $data)
                    ? ($data['destination'] !== '' ? $data['destination'] : $trip->destination)
                    : $trip->destination,
                'destination_address' => $isSuperAdmin && array_key_exists('destination_address', $data)
                    ? ($data['destination_address'] ?? null)
                    : $trip->destination_address,
                'guest_pickup_location' => $isSuperAdmin && array_key_exists('guest_pickup_location', $data)
                    ? ($data['guest_pickup_location'] ?? null)
                    : $trip->guest_pickup_location,
                'guest_institution' => $isSuperAdmin && array_key_exists('guest_institution', $data)
                    ? ($data['guest_institution'] ?? null)
                    : $trip->guest_institution,
                'cargo_pickup_location' => $isSuperAdmin && array_key_exists('cargo_pickup_location', $data)
                    ? ($data['cargo_pickup_location'] ?? null)
                    : $trip->cargo_pickup_location,
                'cargo_description' => $isSuperAdmin && array_key_exists('cargo_description', $data)
                    ? ($data['cargo_description'] ?? null)
                    : $trip->cargo_description,
                'purpose' => $isSuperAdmin && array_key_exists('purpose', $data)
                    ? ($data['purpose'] !== '' ? $data['purpose'] : $trip->purpose)
                    : $trip->purpose,
                'passenger_count' => $isSuperAdmin && array_key_exists('passenger_count', $data)
                    ? ($data['passenger_count'] ?? $trip->passenger_count)
                    : $trip->passenger_count,
                'priority' => $isSuperAdmin
                    ? ($data['priority'] ?? $trip->priority)
                    : $trip->priority,
                'requested_priority' => $isSuperAdmin && array_key_exists('requested_priority', $data)
                    ? ($data['requested_priority'] ?? null)
                    : null,
                'urgency_notes' => $isSuperAdmin && array_key_exists('urgency_notes', $data)
                    ? ($data['urgency_notes'] ?? null)
                    : null,
                'requires_loading_assistance' => $isSuperAdmin && array_key_exists('requires_loading_assistance', $data)
                    ? (bool) ($data['requires_loading_assistance'] ?? false)
                    : $trip->requires_loading_assistance,
                'notes' => $isSuperAdmin && array_key_exists('notes', $data)
                    ? ($data['notes'] ?? null)
                    : $trip->notes,
                'bod_link' => $isSuperAdmin && array_key_exists('bod_link', $data)
                    ? ($data['bod_link'] !== '' ? $data['bod_link'] : null)
                    : $trip->bod_link,
                'updated_by' => $user->id,
            ]);

            // Sinkronkan ulang daftar penumpang (SuperAdmin, semua status).
            if ($isSuperAdmin && array_key_exists('passengers', $data)) {
                $trip->passengers()->delete();

                foreach ($data['passengers'] ?? [] as $passengerData) {
                    $trip->passengers()->create($passengerData);
                }
            }

            // Trip BOD: driver dipilih langsung di form (bukan via panel
            // assignment dispatcher). Sinkronkan assigned_driver_id saat edit.
            if ($isSuperAdmin && array_key_exists('driver_id', $data) && $trip->isBodTrip()) {
                $driverId = $data['driver_id'] ? (int) $data['driver_id'] : null;

                if ($driverId && (int) $trip->assigned_driver_id !== $driverId) {
                    $driver = Driver::with('user')->find($driverId);

                    if ($driver && ! $driver->isInactive()) {
                        $trip->update([
                            'assigned_driver_id' => $driver->id,
                            'updated_by' => $user->id,
                        ]);

                        // Buat ulang assignment utama agar riwayat penugasan tetap konsisten.
                        $trip->assignments()->where('role', TripAssignment::ROLE_MAIN)->delete();
                        $trip->assignments()->create([
                            'driver_id' => $driver->id,
                            'vehicle_id' => null,
                            'assigned_by' => $user->id,
                            'assigned_at' => now(),
                            'driver_accepted_at' => now(),
                            'driver_response' => TripAssignment::RESPONSE_ACCEPTED,
                        ]);

                        $driver->user->notify(new DriverAssigned($trip->fresh()));
                    }
                }
            }

            // Muat barang: pemohon bisa memilih supir siapa saja yang ikut
            // muat — sinkronkan ulang penugasan saat edit.
            $supportDriverIds = collect($data['loading_support_driver_ids'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique()
                ->values();

            if ($isSuperAdmin && array_key_exists('loading_support_driver_ids', $data)) {
                $trip->assignments()
                    ->where('role', TripAssignment::ROLE_LOADING_SUPPORT)
                    ->delete();

                $trip->loadingRequests()->delete();

                if ($supportDriverIds->isNotEmpty()) {
                    $this->assignLoadingSupportDrivers($trip, $supportDriverIds->all(), $user);

                    // Supir yang ditetapkan/diubah Superadmin di DRAFT tetap
                    // menunggu persetujuan loading agar "mana yang
                    // diperbolehkan" tetap terkendali di alur approval.
                    if (! $isSuperAdmin || $trip->status === TripRequest::STATUS_DRAFT) {
                        app(LoadingApprovalService::class)->requestApproval($trip->fresh());
                    }
                }
            }

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'UPDATE_TRIP',
                'module' => 'TripRequest',
                'record_type' => 'TripRequest',
                'record_id' => $trip->id,
                'old_value' => json_encode(['status' => $trip->getOriginal('status')]),
                'new_value' => json_encode([
                    'destination' => $trip->destination,
                    'departure_time' => (string) $trip->departure_time,
                    'passenger_count' => $trip->passenger_count,
                    'loading_support_driver_ids' => $supportDriverIds->all(),
                    'is_superadmin_edit' => $isSuperAdmin,
                ]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $trip->fresh();
        });
    }

    /**
     * Notify superadmin when a trip is created from a department.
     */
    public function notifySuperadminOnTripCreation(TripRequest $trip): void
    {
        // Request baru: Superadmin (persetujuan) + Dispatcher (penugasan
        // driver yang dibutuhkan) sesuai tanggung jawab masing-masing.
        NotificationRecipientService::operationsTeam()
            ->each(fn ($recipient) => $recipient->notify(new TripCreatedNotification($trip)));

        // Web Push native (Chrome/Edge/dst) — perangkat yang berlangganan.
        NotificationRecipientService::pushAll(
            NotificationRecipientService::operationsTeam(),
            'Request Perjalanan Baru',
            ($trip->requestor?->name ?? 'Pemohon').': '.($trip->destination ?? '-').', '
                .optional($trip->departure_time)->format('d M Y H.i').' WIB — Menunggu tindakan.',
            '/trips/'.$trip->id,
        );
    }

    /**
     * Notify superadmin when a driver is assigned to a trip.
     */
    public function notifySuperadminOnDriverAssignment(TripAssignment $assignment): void
    {
        $superadmins = User::whereHas('role', function ($q) {
            $q->whereIn('name', ['SUPERADMIN']);
        })->get();

        if (empty($superadmins)) {
            return;
        }

        foreach ($superadmins as $superadmin) {
            $link = $this->buildNotificationLink($superadmin);
            if ($link) {
                $superadmin->notify(new DriverAssignedNotification($assignment));
            }
        }
    }

    protected function buildNotificationLink(?User $user): ?string
    {
        return $user?->phone;
    }

    public function assignDriver(AssignDriverRequest $request, TripRequest $trip): RedirectResponse
    {
        if ($trip->status !== TripRequest::STATUS_DRAFT) {
            throw new \Exception('Hanya trip draft yang dapat ditetapkan driver.');
        }

        $this->tripService->assignDriverAndVehicle($trip, $request->driver_id, $request->vehicle_id);

        // Notifikasi ke superadmin saat driver ditetapkan
        $this->notifySuperadminOnDriverAssignment($trip->assignment);

        return back()->with('success', 'Driver dan kendaraan berhasil ditugaskan. Notifikasi dikirim ke superadmin.');
    }

    public function submitTrip(TripRequest $trip, $user): TripRequest
    {
        if ($trip->status !== TripRequest::STATUS_DRAFT) {
            throw new \Exception('Hanya trip draft yang dapat disubmit.');
        }

        $oldStatus = $trip->status;
        $trip->update([
            'status' => TripRequest::STATUS_SUBMITTED,
            'updated_by' => $user->id,
        ]);

        $this->logStatus($trip, $oldStatus, TripRequest::STATUS_SUBMITTED, $user);

        $trip->update([
            'status' => TripRequest::STATUS_WAITING_APPROVAL,
            'updated_by' => $user->id,
        ]);

        $this->logStatus($trip, TripRequest::STATUS_SUBMITTED, TripRequest::STATUS_WAITING_APPROVAL, $user);

        $trip->requestor->notify(new TripSubmitted($trip));

        return $trip->fresh();
    }

    public function approveTrip(
        TripRequest $trip,
        $user,
        ?string $notes = null,
        ?string $priority = null
    ): TripRequest {
        if ($trip->status !== TripRequest::STATUS_WAITING_APPROVAL) {
            throw new \Exception('Trip ini tidak dapat disetujui.');
        }

        $oldStatus = $trip->status;

        // Hanya SuperAdmin yang menetapkan prioritas final.
        // Prioritas lama tetap dipertahankan bila tidak diberikan.
        $finalPriority = $trip->priority;
        $prioritySetBy = $trip->priority_set_by;

        if ($priority && in_array($user->role?->name, ['SUPERADMIN'], true)) {
            $finalPriority = $priority;
            $prioritySetBy = 'SUPERADMIN';
        }

        $trip->update([
            'status' => TripRequest::STATUS_APPROVED,
            'approved_by' => $user->id,
            'approved_at' => now(),
            'approval_notes' => $notes,
            'priority' => $finalPriority,
            'priority_set_by' => $prioritySetBy,
            'updated_by' => $user->id,
        ]);

        $this->logStatus($trip, $oldStatus, TripRequest::STATUS_APPROVED, $user);

        // Create approval record
        $trip->approvals()->create([
            'approver_id' => $user->id,
            'decision' => 'APPROVE',
            'notes' => $notes,
            'decided_at' => now(),
        ]);

        // Move to WAITING_DRIVER status — kecuali muat barang: aktivitas
        // internal kantor, tidak memerlukan penugasan driver.
        if ($trip->request_type === TripRequest::TYPE_CARGO_PICKUP) {
            $trip->update(['status' => TripRequest::STATUS_APPROVED]);
        } else {
            $trip->update(['status' => TripRequest::STATUS_WAITING_DRIVER]);
            $this->logStatus($trip, TripRequest::STATUS_APPROVED, TripRequest::STATUS_WAITING_DRIVER, $user);
        }

        // Send notification to requestor
        $trip->requestor->notify(new TripApproved($trip));
        // Dispatcher perlu tahu trip siap ditugaskan (perlu tindakan).
        if ($trip->status === TripRequest::STATUS_WAITING_DRIVER) {
            NotificationRecipientService::dispatchers()
                ->each(fn ($dispatcher) => $dispatcher->notify(new TripCreatedNotification($trip)));
        }

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'APPROVE_TRIP',
            'module' => 'TripRequest',
            'record_type' => 'TripRequest',
            'record_id' => $trip->id,
            'old_value' => json_encode(['status' => $oldStatus]),
            'new_value' => json_encode(['status' => TripRequest::STATUS_WAITING_DRIVER]),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $trip->fresh();
    }

    public function rejectTrip(TripRequest $trip, $user, string $reason): TripRequest
    {
        if ($trip->status !== TripRequest::STATUS_WAITING_APPROVAL) {
            throw new \Exception('Trip ini tidak dapat ditolak.');
        }

        $oldStatus = $trip->status;
        $trip->update([
            'status' => TripRequest::STATUS_REJECTED,
            'rejection_reason' => $reason,
            'updated_by' => $user->id,
        ]);

        $this->logStatus($trip, $oldStatus, TripRequest::STATUS_REJECTED, $user);

        $trip->approvals()->create([
            'approver_id' => $user->id,
            'decision' => 'REJECT',
            'notes' => $reason,
            'decided_at' => now(),
        ]);

        // Send notification to requestor
        $trip->requestor->notify(new TripRejected($trip, $reason));

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'REJECT_TRIP',
            'module' => 'TripRequest',
            'record_type' => 'TripRequest',
            'record_id' => $trip->id,
            'old_value' => json_encode(['status' => $oldStatus]),
            'new_value' => json_encode(['status' => TripRequest::STATUS_REJECTED]),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $trip->fresh();
    }

    /**
     * Tetapkan driver untuk trip BOD dan kirim permintaan ke WhatsApp driver.
     *
     * Beda dengan assignDriverAndVehicle():
     * - tanpa kendaraan (kendaraan ditentukan belakangan oleh dispatcher),
     * - tanpa alur konfirmasi driver (PENDING/ACCEPTED) — trip langsung masuk
     *   status ON_TRIP-like WORKING: tidak perlu "assignment" lagi dari driver,
     * - pesan WhatsApp langsung dikirim otomatis ke nomor driver.
     *
     * @param  array{wa_link?: string|null}  &$meta  Output: tautan wa.me bila
     *                                               gateway otomatis tidak aktif.
     */
    public function assignDriverForBod(TripRequest $trip, $user, int $driverId, array &$meta = []): TripRequest
    {
        return DB::transaction(function () use ($trip, $user, $driverId, &$meta) {
            $driver = Driver::with('user')->findOrFail($driverId);

            if ($driver->isInactive()) {
                $label = Driver::statusLabels()[$driver->status] ?? $driver->status;
                throw new \Exception("Driver berstatus {$label} dan tidak dapat ditugaskan.");
            }

            $this->validateDriverAvailability($driver, $trip);

            $oldStatus = $trip->status;

            $trip->update([
                'status' => TripRequest::STATUS_DRIVER_ACCEPTED,
                'assigned_driver_id' => $driver->id,
                'updated_by' => $user->id,
            ]);

            $trip->assignment()->create([
                'driver_id' => $driver->id,
                'vehicle_id' => null,
                'assigned_by' => $user->id,
                'assigned_at' => now(),
                'driver_accepted_at' => now(),
                'driver_response' => TripAssignment::RESPONSE_ACCEPTED,
            ]);

            $this->logStatus($trip, $oldStatus, TripRequest::STATUS_DRIVER_ACCEPTED, $user);
            // Trip terjadwal tetap membuat driver STANDBY sampai hari H.
            $this->syncDriverStatus($driver, $this->driverStatusAfterAssignment($trip), 'STANDBY', $user);

            $driver->user->notify(new DriverAssigned($trip));
            $this->pushAssignmentToDriver($trip, $driver->user);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'ASSIGN_DRIVER_BOD',
                'module' => 'TripRequest',
                'record_type' => 'TripRequest',
                'record_id' => $trip->id,
                'old_value' => json_encode(['driver_id' => null]),
                'new_value' => json_encode(['driver_id' => $driver->id, 'via' => 'BOD']),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            // Kirim langsung trip request ke WhatsApp driver.
            $meta = $this->sendTripRequestToDriver($trip, $driver);

            return $trip->fresh();
        });
    }

    /**
     * Kirim detail trip request ke WhatsApp driver.
     *
     * @return array{wa_link: ?string, sent: bool}
     */
    protected function sendTripRequestToDriver(TripRequest $trip, Driver $driver): array
    {
        $whatsApp = app(WhatsAppService::class);
        $phone = $driver->user?->phone ?: $driver->phone;
        $number = $whatsApp->normalizeNumber($phone);

        if (! $number) {
            return ['wa_link' => null, 'sent' => false];
        }

        $message = $this->buildBodTripMessage($trip, $driver);
        $result = $whatsApp->send($number, $message);

        // Gateway otomatis (fonnte/wablas) sukses -> pesan sudah terkirim.
        // Mode link / fallback -> sediakan tautan wa.me agar pengguna bisa
        // mengirim manual dengan satu klik.
        $viaLink = ($result['driver'] ?? '') === 'link';

        return [
            'wa_link' => ($result['link'] ?? null) ?: $whatsApp->buildWaLink($number, $message),
            'sent' => (bool) ($result['ok'] ?? false) && ! $viaLink,
        ];
    }

    /**
     * Susun pesan trip request untuk driver BOD.
     */
    protected function buildBodTripMessage(TripRequest $trip, Driver $driver): string
    {
        // departure_time disimpan sebagai waktu LOKAL WIB (cast string).
        // Parse eksplisit di Asia/Jakarta TANPA konversi — memanggil
        // ->timezone('Asia/Jakarta') pada app.timezone=UTC menggeser jam +7
        // (bug 07:00 tampil 14:00 di pesan WhatsApp driver).
        $fmt = fn ($value) => $value
            ? Carbon::parse($value, 'Asia/Jakarta')->format('d M Y H.i').' WIB'
            : '-';

        $message = "━━━━━━━━━━━━━━━━━━━━━\n"
            ."*TUGASAN TRIP (BOD)*\n"
            .''."━━━━━━━━━━━━━━━━━━━━━\n"
            ."No. Trip    : *{$trip->trip_number}*\n"
            .'Departemen  : *'.($trip->department?->name ?? '-')."*\n"
            .'Tujuan      : *'.($trip->destination ?: '-')."*\n"
            .'Keperluan   : '.($trip->purpose ?: '-')."\n"
            .'Berangkat   : '.$fmt($trip->departure_time)."\n"
            .'Penumpang   : '.($trip->passenger_count ?? '-')."\n"
            .'Prioritas   : '.($trip->priority ?? '-')."\n";

        if ($trip->bod_link) {
            $message .= 'Tautan      : '.$trip->bod_link."\n";
        }

        return $message
            .''."━━━━━━━━━━━━━━━━━━━━━\n"
            .'Driver      : *'.($driver->user?->name ?? '-')."*\n\n"
            .'Mohon konfirmasi kesiapan kepada admin. Terima kasih.';
    }

    /**
     * Tetapkan driver utama + kendaraan untuk sebuah trip.
     *
     * Opsi `$additionalDriverIds` (feature multi-driver Purchasing dengan
     * bantuan loading) menambahkan driver pendukung loading. Seluruh driver
     * divalidasi (status, konflik jadwal, kesediaan loading) di dalam satu
     * transaksi database.
     *
     * @param  array<int, int>  $additionalDriverIds
     */
    public function assignDriverAndVehicle(
        TripRequest $trip,
        $user,
        int $driverId,
        int $vehicleId,
        array $additionalDriverIds = []
    ): TripRequest {
        return DB::transaction(function () use ($trip, $user, $driverId, $vehicleId, $additionalDriverIds) {
            // Kunci baris trip agar dua dispatcher tidak menugaskan bersamaan.
            $trip = TripRequest::whereKey($trip->getKey())->lockForUpdate()->firstOrFail();

            $driver = Driver::findOrFail($driverId);
            $vehicle = Vehicle::findOrFail($vehicleId);

            // Compatibility check: driver must be allowed to use the vehicle
            if (! $driver->allowedVehicles()->whereKey($vehicle->id)->exists()) {
                throw new \Exception('Driver tidak diizinkan menggunakan kendaraan ini.');
            }

            // Conflict check: driver availability and schedule
            $this->validateDriverAvailability($driver, $trip);

            // Conflict check: vehicle availability and schedule
            $this->validateVehicleAvailability($vehicle, $trip);

            // Driver harus bertugas (tidak sedang sakit / off / cuti)
            if ($driver->isInactive()) {
                $label = Driver::statusLabels()[$driver->status] ?? $driver->status;
                throw new \Exception("Driver berstatus {$label} dan tidak dapat ditugaskan.");
            }

            // Vehicle must be active and available for assignment
            if (in_array($vehicle->status, ['MAINTENANCE', 'OUT_OF_SERVICE', 'ON_TRIP'])) {
                throw new \Exception('Kendaraan tidak tersedia untuk ditugaskan.');
            }

            // Loading assistance check
            if ($trip->requires_loading_assistance && ! $driver->willing_to_load) {
                throw new \Exception('Driver tidak bersedia membantu loading. Pilih driver lain yang bersedia.');
            }

            // Driver pendukung loading (khusus trip ber-bantuan loading)
            $supportDrivers = $this->resolveLoadingSupportDrivers($trip, $driver, $additionalDriverIds);

            $oldStatus = $trip->status;

            // Update trip
            $trip->update([
                'status' => TripRequest::STATUS_DRIVER_ASSIGNED,
                'assigned_driver_id' => $driver->id,
                'assigned_vehicle_id' => $vehicle->id,
                'updated_by' => $user->id,
            ]);

            // Update vehicle status
            $vehicle->update(['status' => 'ASSIGNED']);

            // Create assignment record (driver utama)
            $trip->assignments()->create([
                'driver_id' => $driver->id,
                'vehicle_id' => $vehicle->id,
                'role' => TripAssignment::ROLE_MAIN,
                'assigned_by' => $user->id,
                'assigned_at' => now(),
                'driver_response' => TripAssignment::RESPONSE_PENDING,
            ]);

            // Create loading request if needed
            if ($trip->requires_loading_assistance) {
                $trip->loadingRequests()->create([
                    'driver_id' => $driver->id,
                    'status' => LoadingRequest::STATUS_PENDING,
                ]);
            }

            // Assignment + loading request untuk driver pendukung
            foreach ($supportDrivers as $supportDriver) {
                $trip->assignments()->create([
                    'driver_id' => $supportDriver->id,
                    'vehicle_id' => null,
                    'role' => TripAssignment::ROLE_LOADING_SUPPORT,
                    'assigned_by' => $user->id,
                    'assigned_at' => now(),
                    'driver_response' => TripAssignment::RESPONSE_PENDING,
                ]);

                $trip->loadingRequests()->create([
                    'driver_id' => $supportDriver->id,
                    'status' => LoadingRequest::STATUS_PENDING,
                    'notes' => 'Driver pendukung loading',
                ]);

                // Trip terjadwal membuat driver pendukung juga tetap STANDBY.
                $this->syncDriverStatus($supportDriver, $this->driverStatusAfterAssignment($trip), 'STANDBY', $user);
            }

            $this->logStatus($trip, $oldStatus, TripRequest::STATUS_DRIVER_ASSIGNED, $user);

            // Log driver status change (dilewati bila driver sedang tidak bekerja).
            // Trip terjadwal masa depan membuat driver tetap STANDBY.
            $this->syncDriverStatus($driver, $this->driverStatusAfterAssignment($trip), 'STANDBY', $user);

            // Send notification to setiap driver yang ditugaskan
            foreach ($this->assignedDriverUsers($trip, $driver, $supportDrivers) as $driverUser) {
                $driverUser->notify(new DriverAssigned($trip));
                $this->pushAssignmentToDriver($trip, $driverUser);
            }

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'ASSIGN_DRIVER',
                'module' => 'TripRequest',
                'record_type' => 'TripRequest',
                'record_id' => $trip->id,
                'old_value' => json_encode(['driver_id' => null, 'vehicle_id' => null]),
                'new_value' => json_encode([
                    'driver_id' => $driver->id,
                    'vehicle_id' => $vehicle->id,
                    'loading_support_driver_ids' => $supportDrivers->pluck('id')->values()->all(),
                ]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $trip->fresh();
        });
    }

    /**
     * Validasi & muat driver pendukung loading.
     *
     * @param  array<int, int>  $additionalDriverIds
     * @return Collection<int, Driver>
     */
    protected function resolveLoadingSupportDrivers(
        TripRequest $trip,
        Driver $mainDriver,
        array $additionalDriverIds
    ): Collection {
        $ids = collect($additionalDriverIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->reject(fn ($id) => $id === (int) $mainDriver->id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        if (! $this->allowsMultipleDrivers($trip)) {
            throw new \Exception('Penugasan lebih dari satu driver hanya untuk pengajuan Purchasing dengan bantuan loading.');
        }

        $drivers = Driver::with('user')->whereIn('id', $ids)->get();

        if ($drivers->count() !== $ids->count()) {
            throw new \Exception('Sebagian driver pendukung yang dipilih tidak valid.');
        }

        foreach ($drivers as $driver) {
            if ($driver->isInactive()) {
                $label = Driver::statusLabels()[$driver->status] ?? $driver->status;
                throw new \Exception("Driver {$driver->user?->name} berstatus {$label} dan tidak dapat ditugaskan.");
            }

            if (! $driver->willing_to_load) {
                throw new \Exception("Driver {$driver->user?->name} tidak bersedia membantu loading. Pilih driver lain yang bersedia.");
            }

            $this->validateDriverAvailability($driver, $trip);
        }

        return $drivers;
    }

    /**
     * Kumpulkan akun user semua driver yang ditugaskan (utama + pendukung).
     *
     * @param  Collection<int, Driver>  $supportDrivers
     * @return Collection<int, User>
     */
    protected function assignedDriverUsers(TripRequest $trip, Driver $mainDriver, Collection $supportDrivers): Collection
    {
        $users = collect([$mainDriver->user])->filter();

        foreach ($supportDrivers as $supportDriver) {
            if ($supportDriver->user) {
                $users->push($supportDriver->user);
            }
        }

        return $users->unique('id')->values();
    }

    /**
     * Multi-driver hanya berlaku untuk trip yang membutuhkan bantuan loading.
     */
    public function allowsMultipleDrivers(TripRequest $trip): bool
    {
        return (bool) $trip->requires_loading_assistance;
    }

    /**
     * Cek apakah trip berasal dari departemen Purchasing / pengadaan barang.
     */
    protected function isPurchasingLoadingTrip(array $data, ?int $departmentId): bool
    {
        if (empty($data['requires_loading_assistance'])) {
            return false;
        }

        $departmentName = Department::whereKey($departmentId)->value('name');

        return is_string($departmentName)
            && str_contains(mb_strtolower($departmentName), 'purchasing');
    }

    /**
     * Cek konflik jadwal driver.
     *
     * Konflik dibaca dari tabel `trip_assignments` (bukan kolom driver.status)
     * sehingga driver yang sedang STANDBY karena trip-nya belum masuk tanggal
     * tetap terdeteksi bila jadwalnya bentrok.
     */
    protected function validateDriverAvailability(Driver $driver, TripRequest $trip): void
    {
        $newDeparture = $trip->departure_time;
        $newReturn = $this->scheduleEnd($trip);

        $conflictTrips = TripRequest::query()
            ->whereKeyNot($trip->getKey())
            ->whereIn('status', TripRequest::driverBlockingStatuses())
            ->where(function ($query) use ($driver) {
                $query->where('assigned_driver_id', $driver->id)
                    ->orWhereHas('assignments', fn ($q) => $q->where('driver_id', $driver->id));
            })
            ->get();

        foreach ($conflictTrips as $existingTrip) {
            if ($this->timeRangesOverlap(
                $existingTrip->departure_time,
                $this->scheduleEnd($existingTrip),
                $newDeparture,
                $newReturn
            )) {
                throw new \Exception('Driver tidak tersedia pada waktu tersebut karena memiliki perjalanan lain.');
            }
        }
    }

    /**
     * Batas akhir jadwal sebuah trip untuk pengecekan konflik.
     */
    protected function scheduleEnd(TripRequest $trip): Carbon
    {
        $end = $trip->estimated_return_time ?? $trip->departure_time;

        return Carbon::parse($end);
    }

    /**
     * True bila jadwal trip masih di masa depan (belum hari H).
     */
    public function isScheduledInFuture(TripRequest $trip): bool
    {
        return $trip->departure_time !== null
            && Carbon::parse($trip->departure_time)->isAfter(Carbon::now()->endOfDay());
    }

    /**
     * Status driver setelah ditugaskan.
     *
     * Driver yang ditugaskan tetap berstatus STANDBY selama perjalanan belum
     * dimulai — driver masih dapat dipilih untuk trip lain (konflik jadwal
     * tetap dicek dari tabel trip_assignments). Status baru berubah menjadi
     * ON_TRIP (sedang bertugas) tepat saat driver memulai perjalanan
     * (Start Trip), dan kembali STANDBY setelah perjalanan selesai.
     */
    protected function driverStatusAfterAssignment(TripRequest $trip): string
    {
        return Driver::STATUS_STANDBY;
    }

    /**
     * Bila driver masih tercatat ASSIGNED/ACCEPTED padahal trip-nya sudah
     * selesai / dibatalkan / dijadwalkan di masa depan, kembalikan ke STANDBY.
     */
    protected function releaseDriverIfIdle(?Driver $driver, $user = null, ?int $tripId = null): void
    {
        if (! $driver || $driver->isInactive()) {
            return;
        }

        // Trip yang sedang diproses tidak dihitung (misal baru saja selesai).
        $tripId = $tripId ?? 0;

        $stillWorking = TripRequest::query()
            ->whereIn('status', [
                TripRequest::STATUS_ON_TRIP,
                TripRequest::STATUS_COMPLETION_SUBMITTED,
            ])
            ->whereKeyNot($tripId ?? 0)
            ->where(function ($query) use ($driver) {
                $query->where('assigned_driver_id', $driver->id)
                    ->orWhereHas('assignments', fn ($q) => $q->where('driver_id', $driver->id));
            })
            ->exists();

        // Trip hari ini yang MASIH berjalan (trip yang baru selesai tidak
        // menghalangi driver kembali STANDBY).
        $hasTripToday = TripRequest::query()
            ->whereIn('status', [
                TripRequest::STATUS_ON_TRIP,
                TripRequest::STATUS_COMPLETION_SUBMITTED,
            ])
            ->whereKeyNot($tripId)
            ->whereDate('departure_time', Carbon::today())
            ->where(function ($query) use ($driver) {
                $query->where('assigned_driver_id', $driver->id)
                    ->orWhereHas('assignments', fn ($q) => $q->where('driver_id', $driver->id));
            })
            ->exists();

        if ($stillWorking || $hasTripToday) {
            return;
        }

        $this->syncDriverStatus($driver, Driver::STATUS_STANDBY, $driver->status, $user);
    }

    protected function validateVehicleAvailability(Vehicle $vehicle, TripRequest $trip): void
    {
        $conflictTrips = TripRequest::where('assigned_vehicle_id', $vehicle->id)
            ->whereIn('status', ['ON_TRIP', 'DRIVER_ACCEPTED', 'READY_TO_DEPART', 'DRIVER_ASSIGNED'])
            ->get();

        foreach ($conflictTrips as $existingTrip) {
            $existingDeparture = $existingTrip->departure_time;
            $existingReturn = $existingTrip->estimated_return_time ?? $existingTrip->departure_time;
            $newDeparture = $trip->departure_time;
            $newReturn = $trip->estimated_return_time ?? $trip->departure_time;

            if ($this->timeRangesOverlap($existingDeparture, $existingReturn, $newDeparture, $newReturn)) {
                throw new \Exception('Kendaraan tidak tersedia pada waktu tersebut karena memiliki perjalanan lain.');
            }
        }
    }

    protected function timeRangesOverlap($start1, $end1, $start2, $end2): bool
    {
        $start1 = Carbon::parse($start1);
        $end1 = Carbon::parse($end1);
        $start2 = Carbon::parse($start2);
        $end2 = Carbon::parse($end2);

        return $start1 < $end2 && $start2 < $end1;
    }

    public function driverResponse(TripRequest $trip, $user, string $action, ?string $reason = null): TripRequest
    {
        $driver = $user->driver;
        if (! $driver || $trip->assigned_driver_id !== $driver->id) {
            throw new \Exception('Anda tidak memiliki akses ke penugasan ini.');
        }

        return DB::transaction(function () use ($trip, $user, $action, $reason, $driver) {
            if ($action === 'reject') {
                $oldStatus = $trip->status;
                $trip->update([
                    'status' => TripRequest::STATUS_DRIVER_REJECTED,
                    'updated_by' => $user->id,
                ]);
                $this->logStatus($trip, $oldStatus, TripRequest::STATUS_DRIVER_REJECTED, $user);

                $trip->assignment()->update([
                    'driver_response' => TripAssignment::RESPONSE_REJECTED,
                    'driver_rejection_reason' => $reason,
                ]);

                $this->releaseDriverIfIdle($driver, $user);
                $trip->vehicle?->update(['status' => 'AVAILABLE']);
                AuditLog::create([
                    'user_id' => $user->id,
                    'action' => 'DRIVER_REJECT',
                    'module' => 'TripRequest',
                    'record_type' => 'TripRequest',
                    'record_id' => $trip->id,
                    'old_value' => json_encode(['status' => $oldStatus]),
                    'new_value' => json_encode(['status' => TripRequest::STATUS_DRIVER_REJECTED, 'reason' => $reason]),
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);

                // Superadmin + Dispatcher mendapat notifikasi bahwa driver
                // menolak penugasan sehingga dapat mengganti driver pada
                // Trip Request yang sama (tindak lanjut operasional).
                NotificationRecipientService::operationsTeam()
                    ->each(fn ($recipient) => $recipient->notify(
                        new DriverRejectedAssignment($trip, $driver->user?->name, $reason)
                    ));

                // Web Push native: penolakan butuh tindak lanjut operasional.
                NotificationRecipientService::pushAll(
                    NotificationRecipientService::operationsTeam(),
                    'Driver Menolak Penugasan',
                    ($driver->user?->name ?? 'Driver')." menolak {$trip->trip_number}. Perlu penggantian driver.",
                    '/trips/'.$trip->id,
                );

                return $trip->fresh();
            }

            if ($action === 'accept') {
                $oldStatus = $trip->status;
                $trip->update([
                    'status' => TripRequest::STATUS_DRIVER_ACCEPTED,
                    'updated_by' => $user->id,
                ]);
                $this->logStatus($trip, $oldStatus, TripRequest::STATUS_DRIVER_ACCEPTED, $user);

                $trip->assignment()->update([
                    'driver_response' => TripAssignment::RESPONSE_ACCEPTED,
                    'driver_accepted_at' => now(),
                ]);

                // Driver yang menerima penugasan tetap STANDBY selama
                // perjalanan belum dimulai (status ON_TRIP baru saat Start Trip).
                $this->syncDriverStatus($driver, Driver::STATUS_STANDBY, $driver->getOriginal('status'), $user);

                AuditLog::create([
                    'user_id' => $user->id,
                    'action' => 'DRIVER_ACCEPT',
                    'module' => 'TripRequest',
                    'record_type' => 'TripRequest',
                    'record_id' => $trip->id,
                    'old_value' => json_encode(['status' => $oldStatus]),
                    'new_value' => json_encode(['status' => TripRequest::STATUS_DRIVER_ACCEPTED]),
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);

                return $trip->fresh();
            }

            throw new \Exception('Aksi tidak valid.');
        });
    }

    /**
     * Penggantian driver pada Trip Request yang sama (Reassign Driver).
     *
     * Trip tetap memakai ID yang sama — TIDAK perlu membuat Trip Request baru.
     * Riwayat penugasan lama TIDAK dihapus: setiap pergantian menambah baris
     * baru pada trip_assignments + audit log, lama tetap tersimpan.
     *
     * Di dalam satu DB transaction agar tidak terjadi penugasan ganda.
     */
    public function reassignDriver(TripRequest $trip, $user, int $driverId, int $vehicleId): TripRequest
    {
        if (! in_array($user->role?->name, ['SUPERADMIN', 'ADMIN'], true)) {
            throw new \Exception('Hanya SuperAdmin / Admin yang dapat mengganti driver.');
        }
        if (! in_array($trip->status, [TripRequest::STATUS_DRIVER_REJECTED, TripRequest::STATUS_WAITING_DRIVER], true)) {
            throw new \Exception('Penggantian driver hanya untuk trip yang ditolak driver / menunggu driver.');
        }

        return DB::transaction(function () use ($trip, $user, $driverId, $vehicleId) {
            $trip = TripRequest::whereKey($trip->getKey())->lockForUpdate()->firstOrFail();
            $previousDriverId = $trip->assigned_driver_id;
            $driver = Driver::with('user')->findOrFail($driverId);
            $vehicle = Vehicle::findOrFail($vehicleId);

            // Driver yang MENOLAK tidak boleh otomatis mendapat penugasan ulang.
            if ((int) $driverId === (int) $previousDriverId) {
                throw new \Exception('Driver yang sama tidak dapat ditugaskan ulang pada trip ini.');
            }
            if ($driver->isInactive()) {
                $label = Driver::statusLabels()[$driver->status] ?? $driver->status;
                throw new \Exception("Driver berstatus {$label} dan tidak dapat ditugaskan.");
            }
            if (! $driver->allowedVehicles()->whereKey($vehicle->id)->exists()) {
                throw new \Exception('Driver tidak diizinkan menggunakan kendaraan ini.');
            }
            $this->validateDriverAvailability($driver, $trip);
            $this->validateVehicleAvailability($vehicle, $trip);
            if (in_array($vehicle->status, ['MAINTENANCE', 'OUT_OF_SERVICE', 'ON_TRIP'])) {
                throw new \Exception('Kendaraan tidak tersedia untuk ditugaskan.');
            }
            if ($trip->requires_loading_assistance && ! $driver->willing_to_load) {
                throw new \Exception('Driver tidak bersedia membantu loading. Pilih driver lain yang bersedia.');
            }

            $oldStatus = $trip->status;

            // Status penugasan baru: Menunggu Konfirmasi driver baru.
            $trip->update([
                'status' => TripRequest::STATUS_DRIVER_ASSIGNED,
                'assigned_driver_id' => $driver->id,
                'assigned_vehicle_id' => $vehicle->id,
                'updated_by' => $user->id,
            ]);
            $this->logStatus($trip, $oldStatus, TripRequest::STATUS_DRIVER_ASSIGNED, $user);

            // Riwayat penugasan lama tetap tersimpan (tidak dihapus / ditimpa).
            // Driver lama yang menolak ditandai eksplisit supaya tidak pernah
            // otomatis mendapat penugasan ulang pada trip ini.
            $trip->assignments()
                ->where('role', TripAssignment::ROLE_MAIN)
                ->where('driver_id', $previousDriverId)
                ->get()
                ->each(function (TripAssignment $assignment) {
                    if ($assignment->driver_response === TripAssignment::RESPONSE_PENDING) {
                        $assignment->update([
                            'driver_response' => TripAssignment::RESPONSE_REJECTED,
                            'driver_rejection_reason' => $assignment->driver_rejection_reason ?: 'Diganti oleh SuperAdmin.',
                        ]);
                    }
                });

            // Penugasan BARU untuk driver pengganti.
            $trip->assignments()->create([
                'driver_id' => $driver->id,
                'vehicle_id' => $vehicle->id,
                'role' => TripAssignment::ROLE_MAIN,
                'assigned_by' => $user->id,
                'assigned_at' => now(),
                'driver_response' => TripAssignment::RESPONSE_PENDING,
            ]);

            $vehicle->update(['status' => 'ASSIGNED']);
            $this->syncDriverStatus($driver, $this->driverStatusAfterAssignment($trip), 'STANDBY', $user);

            // Notifikasi penugasan ke driver baru.
            $driver->user?->notify(new DriverAssigned($trip));
            if ($driver->user) {
                $this->pushAssignmentToDriver($trip, $driver->user);
            }

            // Riwayat pergantian driver dicatat pada audit log (append-only).
            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'REASSIGN_DRIVER',
                'module' => 'TripRequest',
                'record_type' => 'TripRequest',
                'record_id' => $trip->id,
                'old_value' => json_encode([
                    'driver_id' => $previousDriverId,
                    'vehicle_id' => $trip->getOriginal('assigned_vehicle_id'),
                    'status' => $oldStatus,
                ]),
                'new_value' => json_encode([
                    'driver_id' => $driver->id,
                    'driver_name' => $driver->user?->name,
                    'vehicle_id' => $vehicle->id,
                    'reassigned_at' => now()->toDateTimeString(),
                    'reassigned_by' => $user->name,
                ]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $trip->fresh();
        });
    }

    public function startTrip(TripRequest $trip, $user): TripRequest
    {
        $driver = $user->driver;

        // Driver utama maupun driver pendukung loading dapat memulai perjalanan.
        if (! $driver || ! $trip->hasDriver($user)) {
            throw new \Exception('Anda tidak memiliki akses ke perjalanan ini.');
        }

        if (! in_array($trip->status, [TripRequest::STATUS_DRIVER_ACCEPTED, TripRequest::STATUS_READY_TO_DEPART])) {
            throw new \Exception('Perjalanan tidak siap untuk dimulai.');
        }

        return DB::transaction(function () use ($trip, $user, $driver) {
            $oldStatus = $trip->status;
            $trip->update([
                'status' => TripRequest::STATUS_ON_TRIP,
                'started_at' => now(),
                'started_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $this->logStatus($trip, $oldStatus, TripRequest::STATUS_ON_TRIP, $user);

            $this->syncDriverStatus($driver, 'ON_TRIP', $driver->getOriginal('status'), $user);

            $trip->vehicle?->update(['status' => 'ON_TRIP']);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'START_TRIP',
                'module' => 'TripRequest',
                'record_type' => 'TripRequest',
                'record_id' => $trip->id,
                'old_value' => json_encode(['status' => $oldStatus, 'started_at' => null]),
                'new_value' => json_encode(['status' => TripRequest::STATUS_ON_TRIP, 'started_at' => now()->toDateTimeString()]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $trip->fresh();
        });
    }

    /**
     * Pengakhiran perjalanan (dual trigger).
     *
     * Driver yang ditugaskan ATAU Employee pemohon dapat menekan "Selesaikan
     * Perjalanan" saat status ON_TRIP. Perjalanan langsung berstatus COMPLETED
     * tanpa perlu approval Admin/SuperAdmin lagi — driver bebas mengakhiri
     * perjalanan sendiri, dan pemohon dapat mengakhirinya bila driver lupa
     * setelah permintaannya selesai/sudah pulang.
     */
    public function submitCompletion(TripRequest $trip, $user, ?string $notes = null): TripRequest
    {
        $role = $user->role?->name;
        $driver = $user->driver;
        $isAssignedDriver = $driver && $trip->hasDriver($user);
        $isRequestor = (int) $trip->requestor_id === (int) $user->id;

        if (! $isAssignedDriver && ! $isRequestor) {
            throw new \Exception('Anda tidak memiliki akses ke perjalanan ini.');
        }

        if (! in_array($role, ['DRIVER', 'EMPLOYEE', 'SUPERADMIN', 'ADMIN'], true) && ! $isRequestor) {
            throw new \Exception('Anda tidak berhak menyelesaikan perjalanan ini.');
        }

        if ($trip->status === TripRequest::STATUS_COMPLETION_SUBMITTED) {
            throw new \Exception('Pengajuan selesai perjalanan sudah dibuat dan sedang menunggu persetujuan.');
        }

        if ($trip->status === TripRequest::STATUS_COMPLETED) {
            throw new \Exception('Perjalanan ini sudah selesai.');
        }

        if ($trip->status !== TripRequest::STATUS_ON_TRIP) {
            throw new \Exception('Perjalanan harus sedang berlangsung untuk dapat diselesaikan.');
        }

        if (! $trip->started_at) {
            throw new \Exception('Perjalanan harus dimulai terlebih dahulu.');
        }

        return DB::transaction(function () use ($trip, $user, $notes, $isAssignedDriver) {
            $trip = TripRequest::whereKey($trip->getKey())->lockForUpdate()->firstOrFail();

            if ($trip->status !== TripRequest::STATUS_ON_TRIP) {
                throw new \Exception('Status perjalanan sudah berubah. Muat ulang halaman.');
            }

            $oldStatus = $trip->status;

            $trip->update([
                'status' => TripRequest::STATUS_COMPLETED,
                'completed_at' => now(),
                'completed_by' => $user->id,
                'actual_return_time' => now(),
                'completion_notes' => $notes !== null && $notes !== '' ? $notes : $trip->completion_notes,
                'updated_by' => $user->id,
            ]);

            $this->logStatus($trip, $oldStatus, TripRequest::STATUS_COMPLETED, $user);

            // Kendaraan kembali AVAILABLE dan semua driver (utama + pendukung
            // loading) kembali STANDBY bila tidak punya trip aktif lain.
            $trip->vehicle?->update(['status' => 'AVAILABLE']);

            $driverIds = $trip->assignments()->pluck('driver_id')->push($trip->assigned_driver_id)
                ->filter()->unique()->values();

            foreach (Driver::whereIn('id', $driverIds)->get() as $driver) {
                $this->releaseDriverIfIdle($driver, $user);
            }

            // Pencatatan otomatis ke Berita Acara (idempoten).
            app(BeritaAcaraService::class)->recordTripCompletion($trip->fresh());

            $this->notifyCompletionApproved($trip);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'COMPLETE_TRIP',
                'module' => 'TripRequest',
                'record_type' => 'TripRequest',
                'record_id' => $trip->id,
                'old_value' => json_encode(['status' => $oldStatus]),
                'new_value' => json_encode([
                    'status' => TripRequest::STATUS_COMPLETED,
                    'completed_at' => now()->toDateTimeString(),
                    'completed_as' => $isAssignedDriver ? 'DRIVER' : 'EMPLOYEE',
                ]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $trip->fresh();
        });
    }

    /**
     * @deprecated Penyelesaian perjalanan kini langsung oleh driver/pemohon
     *             tanpa approval. Method ini hanya meneruskan ke submitCompletion().
     */
    public function completeTrip(TripRequest $trip, $user, ?string $notes = null): TripRequest
    {
        return $this->submitCompletion($trip, $user, $notes);
    }

    /**
     * Notifikasi ke driver & pemohon setelah penyelesaian disetujui.
     */
    protected function notifyCompletionApproved(TripRequest $trip): void
    {
        $recipients = collect();

        if ($trip->requestor) {
            $recipients->push($trip->requestor);
        }

        $driverIds = $trip->assignments()->pluck('driver_id')->push($trip->assigned_driver_id)
            ->filter()->unique()->values();

        $driverUsers = User::whereIn('id', Driver::whereIn('id', $driverIds)->pluck('user_id'))->get();

        $recipients = $recipients->concat($driverUsers)->unique('id');

        foreach ($recipients as $user) {
            $user->notify(new TripCompletionApproved($trip));
        }
    }

    public function cancelTrip(TripRequest $trip, $user): TripRequest
    {
        $oldStatus = $trip->status;
        $trip->update([
            'status' => TripRequest::STATUS_CANCELLED,
            'updated_by' => $user->id,
        ]);
        $this->logStatus($trip, $oldStatus, TripRequest::STATUS_CANCELLED, $user);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'CANCEL_TRIP',
            'module' => 'TripRequest',
            'record_type' => 'TripRequest',
            'record_id' => $trip->id,
            'old_value' => json_encode(['status' => $oldStatus]),
            'new_value' => json_encode(['status' => TripRequest::STATUS_CANCELLED]),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $trip->fresh();
    }

    protected function logStatus(TripRequest $trip, ?string $fromStatus, string $toStatus, $user): void
    {
        $trip->statusLogs()->create([
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changed_by' => $user->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    protected function logDriverStatus(Driver $driver, ?string $fromStatus, string $toStatus, $user): void
    {
        $driver->statusLogs()->create([
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Update status driver melalui alur otomatis perjalanan.
     *
     * Status manual "tidak bekerja" (SICK / OFF_DUTY / LEAVE / UNAVAILABLE)
     * yang ditetapkan SuperAdmin TIDAK BOLEH ditimpa oleh alur otomatis.
     */
    protected function syncDriverStatus(Driver $driver, string $status, ?string $fromStatus = null, $user = null): void
    {
        if ($driver->isInactive()) {
            return; // Pertahankan status tidak-bekerja
        }

        $driver->update(['status' => $status]);
        $driver->update(['last_status_change_at' => now()]);

        if ($user) {
            $this->logDriverStatus($driver, $fromStatus, $status, $user);
        }
    }

    /**
     * Kirim Web Push native ke driver yang ditugaskan.
     */
    protected function pushAssignmentToDriver(TripRequest $trip, User $driverUser): void
    {
        $departureLabel = $trip->departure_time
            ? Carbon::parse($trip->departure_time)->format('d M Y H.i').' WIB'
            : '-';

        NotificationRecipientService::pushAll(
            collect([$driverUser]),
            'Penugasan Perjalanan Baru',
            "Anda ditugaskan pada {$trip->trip_number}: {$trip->destination}, {$departureLabel}.",
            '/trips/'.$trip->id,
        );
    }
}
