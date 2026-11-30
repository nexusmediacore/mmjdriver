<?php

namespace Tests\Feature;

use App\Models\BodTrip;
use App\Models\Department;
use App\Models\Driver;
use App\Models\DriverAttendance;
use App\Models\DriverStatusLog;
use App\Models\User;
use App\Services\AttendanceRecapService;
use App\Services\TripService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BodTripAndAbsenceRecapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    protected function superadmin(): User
    {
        return User::whereHas('role', fn ($q) => $q->where('name', 'SUPERADMIN'))->firstOrFail();
    }

    // ===== Bagian 2: Trip BOD =====

    public function test_bod_trip_can_be_recorded_without_regular_trip_fields(): void
    {
        $user = $this->superadmin();

        $response = $this->actingAs($user)->post(route('admin.bod-trips.store'), [
            'bod_name' => 'Direktur Utama',
            'departure_date' => '2026-11-26',
            'departure_time' => '07:30',
            'notes' => 'Rapat mitra',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('bod_trips', [
            'bod_name' => 'Direktur Utama',
            'departure_time' => '07:30',
            'status' => BodTrip::STATUS_SCHEDULED,
        ]);
    }

    public function test_bod_trip_store_is_forbidden_for_other_roles(): void
    {
        $employee = User::whereHas('role', fn ($q) => $q->where('name', 'EMPLOYEE'))->firstOrFail();

        $response = $this->actingAs($employee)->post(route('admin.bod-trips.store'), [
            'bod_name' => 'X',
            'departure_date' => '2026-11-26',
            'departure_time' => '08:00',
        ]);

        $response->assertForbidden();
        $this->assertSame(0, BodTrip::count());
    }

    public function test_bod_trip_status_can_be_updated_by_authorized_role(): void
    {
        $user = $this->superadmin();
        $trip = BodTrip::create([
            'recorded_by' => $user->id,
            'bod_name' => 'Direktur',
            'departure_date' => '2026-11-26',
            'departure_time' => '07:00',
            'status' => BodTrip::STATUS_SCHEDULED,
        ]);

        $this->actingAs($user)
            ->put(route('admin.bod-trips.status', $trip), ['status' => BodTrip::STATUS_REPORTED_DONE])
            ->assertRedirect();

        $this->assertSame(BodTrip::STATUS_REPORTED_DONE, $trip->fresh()->status);
        $this->assertSame($user->id, $trip->fresh()->status_updated_by);
    }

    public function test_bod_trip_page_is_visible_to_admin_and_superadmin(): void
    {
        $this->actingAs($this->superadmin())
            ->get(route('admin.bod-trips'))
            ->assertOk();
    }

    // ===== Bagian 3: Akurasi jam WhatsApp =====

    public function test_whatsapp_departure_time_is_not_shifted(): void
    {
        $user = $this->superadmin();
        $department = Department::where('code', 'BOD')->firstOrFail();

        $trip = (new TripService)->createTrip([
            'request_type' => 'BUSINESS_TRIP',
            'department_id' => $department->id,
            'destination' => 'Jakarta',
            'purpose' => 'Rapat',
            'trip_date' => '2026-11-26',
            'departure_time' => '2026-11-26 07:00:00',
            'passenger_count' => 1,
            'priority' => 'NORMAL',
        ], $user);

        $this->assertSame('2026-11-26 07:00:00', $trip->departure_time);

        // Nilai yang tampil di pesan WhatsApp harus sama dengan database.
        $driver = Driver::firstOrFail();
        $service = new \ReflectionClass(TripService::class);
        $method = $service->getMethod('buildBodTripMessage');
        $method->setAccessible(true);
        $message = $method->invoke(app(TripService::class), $trip, $driver);

        $this->assertStringContainsString('07.00 WIB', $message);
        $this->assertStringNotContainsString('14.00', $message);
    }

    // ===== Bagian 1: Rekap Tidak Hadir =====

    public function test_absent_rows_exclude_inactive_status_from_alpa(): void
    {
        $driver = Driver::firstOrFail();
        $driver->update(['status' => Driver::STATUS_LEAVE]);

        DriverStatusLog::create([
            'driver_id' => $driver->id,
            'from_status' => Driver::STATUS_STANDBY,
            'to_status' => Driver::STATUS_LEAVE,
            'reason' => 'Cuti tahunan',
        ]);

        $service = app(AttendanceRecapService::class);
        // Anchor hari ini agar log yang baru dibuat selalu masuk periode
        // (aman terhadap pergantian tanggal / perbedaan zona waktu DB).
        $rows = $service->absentRows('daily', now()->toDateString());

        $leaveRows = array_filter($rows, fn ($r) => $r['driver_id'] === $driver->id && $r['status'] === 'Cuti');
        $alpaRows = array_filter($rows, fn ($r) => $r['driver_id'] === $driver->id && $r['status'] === 'Alpa');

        $this->assertNotEmpty($leaveRows);
        $this->assertEmpty($alpaRows);
    }

    public function test_absent_rows_are_filtered_by_period(): void
    {
        $driver = Driver::firstOrFail();
        DriverAttendance::create([
            'driver_id' => $driver->id,
            'date' => '2026-11-25',
            'clock_in_at' => '2026-11-25 07:00:00',
        ]);

        $service = app(AttendanceRecapService::class);

        // Hari 25: hadir -> tidak ada baris alpa untuk driver ini.
        $rows25 = $service->absentRows('daily', '2026-11-25');
        $this->assertEmpty(array_filter($rows25, fn ($r) => $r['driver_id'] === $driver->id));

        // Hari 26: tidak absen -> muncul sebagai Alpa (hari kerja, status aktif).
        $rows26 = $service->absentRows('daily', '2026-11-26');
        $alpa = array_filter($rows26, fn ($r) => $r['driver_id'] === $driver->id && $r['status'] === 'Alpa');
        $this->assertNotEmpty($alpa);
    }
}
